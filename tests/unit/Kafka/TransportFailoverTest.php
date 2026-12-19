<?php
/**
 * This file is part of Swoole.
 *
 * @link     https://www.swoole.com
 * @contact  team@swoole.com
 * @license  https://github.com/swoole/library/blob/master/LICENSE
 */

declare(strict_types=1);

namespace Swoole\Tests\Unit\Kafka;

use Swoole\Kafka\Broker;
use Swoole\Kafka\Client\ClientInterface;
use Swoole\Kafka\Config\CommonConfig;
use Swoole\Kafka\Consumer\Consumer;
use Swoole\Kafka\Consumer\ConsumerConfig;
use Swoole\Kafka\Consumer\OffsetManager;
use Swoole\Kafka\Exception\ConnectionException;
use Swoole\Kafka\Group\GroupManager;
use Swoole\Kafka\Group\Struct\ConsumerGroupMemberAssignment;
use Swoole\Kafka\Group\Struct\ConsumerGroupTopic;
use Swoole\Kafka\Protocol\ErrorCode;
use Swoole\Kafka\Protocol\Fetch\FetchResponse;
use Swoole\Kafka\Protocol\FindCoordinator\FindCoordinatorResponse;
use Swoole\Kafka\Protocol\Heartbeat\HeartbeatResponse;
use Swoole\Kafka\Protocol\Metadata\MetadataResponsePartition;
use Swoole\Kafka\Protocol\Metadata\MetadataResponseTopic;
use Swoole\Tests\TestCase;

/**
 * Transport failures (a broker going down) carry no Kafka error code and must trigger a route refresh.
 *
 * @internal
 * @covers \Swoole\Kafka\Broker
 * @covers \Swoole\Kafka\Consumer\Consumer
 * @covers \Swoole\Kafka\Util\KafkaUtil
 */
class TransportFailoverTest extends TestCase
{
    public function testGetClientSkipsAnUnreachableBroker(): void
    {
        $client = $this->createMock(ClientInterface::class);
        $broker = $this->brokerWithClients(static function (int $brokerId) use ($client): ClientInterface {
            if ($brokerId === 1) {
                throw new ConnectionException('broker 1 is down');
            }

            return $client;
        });
        $this->setBrokerMap($broker, [1 => '127.0.0.1:1', 2 => '127.0.0.1:2']);

        $this->assertSame($client, $broker->getClient());
    }

    public function testGetClientThrowsWhenEveryBrokerIsUnreachable(): void
    {
        $broker = $this->brokerWithClients(static function (): ClientInterface {
            throw new ConnectionException('broker is down');
        });
        $this->setBrokerMap($broker, [1 => '127.0.0.1:1', 2 => '127.0.0.1:2']);

        $this->expectException(ConnectionException::class);
        $broker->getClient();
    }

    public function testFetchRefreshesTheLeaderRouteAfterAConnectionFailure(): void
    {
        $config = (new ConsumerConfig())->setTopic('topic')->setGroupRetrySleep(0);

        $offsetManager = $this->getMockBuilder(OffsetManager::class)->disableOriginalConstructor()->onlyMethods(['getFetchOffset'])->getMock();
        $offsetManager->method('getFetchOffset')->with(0)->willReturn(0);

        $client = $this->createMock(ClientInterface::class);
        $client->expects($this->once())->method('sendRecv')->willThrowException(new ConnectionException('leader is down'));

        $broker = $this->getMockBuilder(Broker::class)->setConstructorArgs([$config])->onlyMethods(['getClient', 'getTopicsMeta', 'invalidateTopics'])->getMock();
        $broker->expects($this->once())->method('getClient')->with(1)->willReturn($client);
        // The refresh must invalidate stale metadata, then refetch and rebuild the leader route.
        $broker->expects($this->once())->method('invalidateTopics')->with(['topic']);
        $broker->method('getTopicsMeta')->willReturn([$this->metadataTopic('topic', 0, 2)]);

        $consumer = $this->consumer($config, $broker);
        $this->setConsumerState($consumer, [
            'manualAssignment'              => true,
            'fetchOptions'                  => [1 => ['topic' => [0]]],
            'consumerGroupMemberAssignment' => (new ConsumerGroupMemberAssignment())->setTopics([
                (new ConsumerGroupTopic())->setTopicName('topic')->setPartitions([0]),
            ]),
        ]);
        $offsetManagers = new \ReflectionProperty(Consumer::class, 'offsetManagers');
        $offsetManagers->setAccessible(true);
        $offsetManagers->setValue($consumer, ['topic' => $offsetManager]);

        try {
            $consumer->fetchForTest();
            $this->fail('a transport failure must propagate to the consume loop');
        } catch (ConnectionException) {
        }

        $fetchOptions = new \ReflectionProperty(Consumer::class, 'fetchOptions');
        $fetchOptions->setAccessible(true);
        $this->assertSame([2 => ['topic' => [0]]], $fetchOptions->getValue($consumer));
    }

    public function testFetchWaitsForElectionThenUsesTheNewLeader(): void
    {
        $config  = (new ConsumerConfig())->setTopic('topic')->setGroupRetrySleep(0);
        $manager = $this->createMock(OffsetManager::class);
        $manager->method('getFetchOffset')->willReturn(10);
        $old = $this->createMock(ClientInterface::class);
        $old->expects($this->once())->method('sendRecv')->willThrowException(new ConnectionException('leader is down'));
        $new = $this->createMock(ClientInterface::class);
        $new->expects($this->once())->method('sendRecv')->willReturn((new FetchResponse())->setTopics([]));
        $broker = $this->createMock(Broker::class);
        $broker->expects($this->exactly(2))->method('getClient')->willReturnMap([[1, $old], [2, $new]]);
        $electing = $this->metadataTopic('topic', 0, -1);
        $electing->getPartitions()[0]->setErrorCode(ErrorCode::LEADER_NOT_AVAILABLE);
        $broker->expects($this->exactly(2))->method('getTopicsMeta')->with(['topic'])->willReturnOnConsecutiveCalls(
            [$electing],
            [$this->metadataTopic('topic', 0, 2)]
        );
        $consumer = $this->consumer($config, $broker);
        $this->setConsumerState($consumer, [
            'manualAssignment'              => true,
            'fetchOptions'                  => [1 => ['topic' => [0]]],
            'offsetManagers'                => ['topic' => $manager],
            'consumerGroupMemberAssignment' => (new ConsumerGroupMemberAssignment())->setTopics([
                (new ConsumerGroupTopic())->setTopicName('topic')->setPartitions([0]),
            ]),
        ]);
        try {
            $consumer->consume();
            $this->fail('Expected a connection failure');
        } catch (ConnectionException) {
        }
        $this->assertNull($consumer->consume());
    }

    public function testHeartbeatRediscoversTheCoordinatorAfterAConnectionFailure(): void
    {
        $config        = (new ConsumerConfig())->setGroupId('group')->setGroupRetrySleep(0);
        $groupManager  = $this->getMockBuilder(GroupManager::class)->disableOriginalConstructor()->onlyMethods(['heartbeat', 'findCoordinator'])->getMock();
        $heartbeatCall = 0;
        $groupManager->expects($this->exactly(2))->method('heartbeat')->willReturnCallback(static function () use (&$heartbeatCall): HeartbeatResponse {
            if (++$heartbeatCall === 1) {
                throw new ConnectionException('coordinator is down');
            }

            return new HeartbeatResponse();
        });
        $groupManager->expects($this->once())->method('findCoordinator')->willReturn((new FindCoordinatorResponse())->setNodeId(3));

        $consumer = $this->consumer($config, $this->createMock(Broker::class));
        $this->setConsumerState($consumer, [
            'groupManager' => $groupManager,
            'memberId'     => 'member',
            'generationId' => 1,
        ]);

        $consumer->heartbeatForTest();
        $this->addToAssertionCount(1);
    }

    /**
     * @param callable(int): ClientInterface $callback
     */
    private function brokerWithClients(callable $callback): Broker
    {
        $broker = $this->getMockBuilder(Broker::class)->setConstructorArgs([new CommonConfig()])->onlyMethods(['getClientByBrokerId'])->getMock();
        $broker->method('getClientByBrokerId')->willReturnCallback($callback);

        return $broker;
    }

    private function consumer(ConsumerConfig $config, Broker $broker): TestConsumer
    {
        /** @var TestConsumer $consumer */
        $consumer = (new \ReflectionClass(TestConsumer::class))->newInstanceWithoutConstructor();
        $this->setConsumerState($consumer, [
            'config' => $config,
            'broker' => $broker,
        ]);

        return $consumer;
    }

    /**
     * @param array<string, mixed> $state
     */
    private function setConsumerState(Consumer $consumer, array $state): void
    {
        foreach ($state as $name => $value) {
            $property = new \ReflectionProperty(Consumer::class, $name);
            $property->setAccessible(true);
            $property->setValue($consumer, $value);
        }
    }

    /**
     * @param array<int, string> $map
     */
    private function setBrokerMap(Broker $broker, array $map): void
    {
        $property = new \ReflectionProperty(Broker::class, 'brokers');
        $property->setAccessible(true);
        $property->setValue($broker, $map);
    }

    private function metadataTopic(string $name, int $partition, int $leader): MetadataResponseTopic
    {
        return (new MetadataResponseTopic())->setName($name)->setPartitions([
            (new MetadataResponsePartition())->setPartitionIndex($partition)->setLeaderId($leader),
        ]);
    }
}

class TestConsumer extends Consumer
{
    public function fetchForTest(): void
    {
        $this->fetchMessages();
    }

    public function heartbeatForTest(): void
    {
        $this->heartbeat();
    }
}
