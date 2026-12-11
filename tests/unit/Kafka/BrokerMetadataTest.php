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
use Swoole\Kafka\Consumer\ConsumerConfig;
use Swoole\Kafka\Exception\KafkaErrorException;
use Swoole\Kafka\Protocol\ErrorCode;
use Swoole\Kafka\Protocol\Metadata\MetadataResponse;
use Swoole\Kafka\Protocol\Metadata\MetadataResponsePartition;
use Swoole\Kafka\Protocol\Metadata\MetadataResponseTopic;
use Swoole\Tests\TestCase;

/**
 * @internal
 * @covers \Swoole\Kafka\Broker
 */
class BrokerMetadataTest extends TestCase
{
    public function testRefreshingATopicReplacesThePreviousCopy(): void
    {
        $orders   = $this->topic('orders');
        $payments = $this->topic('payments');
        $client   = $this->createMock(ClientInterface::class);
        $client->method('sendRecv')->willReturnOnConsecutiveCalls(
            (new MetadataResponse())->setTopics([$orders]),
            (new MetadataResponse())->setTopics([$payments]),
            (new MetadataResponse())->setTopics([$this->topic('orders')]),
        );
        $broker = new Broker(new ConsumerConfig());

        $broker->updateMetadata(['orders'], $client);
        $broker->updateMetadata(['payments'], $client);
        $broker->updateMetadata(['orders'], $client);

        $names = [];
        foreach ($broker->getTopicsMeta() as $topic) {
            $names[] = $topic->getName();
        }
        $this->assertSame(['orders', 'payments'], $names);
    }

    public function testInvalidationForcesANewMetadataRequest(): void
    {
        $client = $this->createMock(ClientInterface::class);
        $client->expects($this->exactly(2))->method('sendRecv')->willReturnOnConsecutiveCalls(
            (new MetadataResponse())->setTopics([$this->topicWithLeader(1)]),
            (new MetadataResponse())->setTopics([$this->topicWithLeader(2)])
        );
        $broker = $this->brokerWithClient($client);

        $this->assertSame(1, $broker->getBrokerIdByTopic('orders', 0));
        $broker->invalidateTopics(['orders']);
        $this->assertSame(2, $broker->getBrokerIdByTopic('orders', 0));
    }

    public function testAnUnelectedLeaderIsRefreshedBeforeReturning(): void
    {
        $client = $this->createMock(ClientInterface::class);
        $client->expects($this->exactly(2))->method('sendRecv')->willReturnOnConsecutiveCalls(
            (new MetadataResponse())->setTopics([$this->topicWithLeader(-1)]),
            (new MetadataResponse())->setTopics([$this->topicWithLeader(2)])
        );
        $broker = $this->brokerWithClient($client);

        $this->assertSame(2, $broker->getBrokerIdByTopic('orders', 0));
    }

    public function testPersistentMissingLeaderThrowsKafkaError(): void
    {
        $client = $this->createMock(ClientInterface::class);
        $client->expects($this->exactly(2))->method('sendRecv')->willReturn((new MetadataResponse())->setTopics([$this->topicWithLeader(-1)]));
        $broker = $this->brokerWithClient($client);

        try {
            $broker->getBrokerIdByTopic('orders', 0);
            $this->fail('leader -1 must not reach getClient(-1)');
        } catch (KafkaErrorException $exception) {
            $this->assertSame(ErrorCode::LEADER_NOT_AVAILABLE, $exception->getCode());
        }
    }

    public function testBrokerAddressParsingSupportsIpv6AndDefaultPorts(): void
    {
        $method = new \ReflectionMethod(Broker::class, 'parseAddress');
        $method->setAccessible(true);

        $this->assertSame(['host' => '::1', 'port' => 9092], $method->invoke(null, '[::1]'));
        $this->assertSame(['host' => '2001:db8::1', 'port' => 9093], $method->invoke(null, '[2001:db8::1]:9093'));
        $this->assertSame(['host' => 'broker', 'port' => 9092], $method->invoke(null, 'broker'));
    }

    private function brokerWithClient(ClientInterface $client): Broker
    {
        $broker = $this->getMockBuilder(Broker::class)->setConstructorArgs([new ConsumerConfig()])->onlyMethods(['getClient'])->getMock();
        $broker->method('getClient')->willReturn($client);

        return $broker;
    }

    private function topicWithLeader(int $leader): MetadataResponseTopic
    {
        return $this->topic('orders')->setPartitions([
            (new MetadataResponsePartition())->setPartitionIndex(0)->setLeaderId($leader)->setErrorCode(ErrorCode::NONE),
        ]);
    }

    private function topic(string $name): MetadataResponseTopic
    {
        return (new MetadataResponseTopic())->setName($name)->setErrorCode(ErrorCode::NONE)->setPartitions([]);
    }
}
