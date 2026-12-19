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
use Swoole\Kafka\Exception\ProduceException;
use Swoole\Kafka\Exception\SocketException;
use Swoole\Kafka\Producer\ProduceMessage;
use Swoole\Kafka\Producer\Producer;
use Swoole\Kafka\Producer\ProducerConfig;
use Swoole\Kafka\Protocol\ErrorCode;
use Swoole\Kafka\Protocol\Produce\PartitionProduceResponse;
use Swoole\Kafka\Protocol\Produce\ProduceRequest;
use Swoole\Kafka\Protocol\Produce\ProduceResponse;
use Swoole\Kafka\Protocol\Produce\TopicProduceResponse;
use Swoole\Tests\TestCase;

/**
 * @internal
 * @covers \Swoole\Kafka\Producer\Producer
 */
class ProducerTest extends TestCase
{
    public function testNoAcknowledgmentStillSendsToEveryLeaderOnce(): void
    {
        $broker = $this->createMock(Broker::class);
        $broker->method('getBrokerIdByTopic')->willReturnCallback(static fn (string $topic, int $partition): int => $partition + 1);
        $clients = [];
        foreach ([1, 2] as $id) {
            $client = $clients[$id] = $this->createMock(ClientInterface::class);
            $client->expects($this->once())->method('send')->with(
                $this->callback(static fn (ProduceRequest $request): bool => $request->getTopics()[0]->getPartitions()[0]->getPartitionIndex() === $id - 1),
                null,
                false
            )->willReturn(1);
            $client->expects($this->never())->method('recv');
        }
        $broker->method('getClient')->willReturnCallback(static fn (int $id): ClientInterface => $clients[$id]);
        $this->producer($broker, (new ProducerConfig())->setAcks(0))->sendBatch([
            new ProduceMessage('topic', 'zero', null, [], 0),
            new ProduceMessage('topic', 'one', null, [], 1),
        ]);
    }

    public function testOnlyFailedPartitionsAreRetried(): void
    {
        $client   = $this->createMock(ClientInterface::class);
        $requests = [];
        $client->expects($this->exactly(2))->method('send')->willReturnCallback(static function (ProduceRequest $request) use (&$requests): int {
            $requests[] = $request;

            return \count($requests);
        });
        $client->expects($this->exactly(2))->method('recv')->willReturnOnConsecutiveCalls(
            $this->produceResponse([0 => ErrorCode::NONE, 1 => ErrorCode::REQUEST_TIMED_OUT]),
            $this->produceResponse([1 => ErrorCode::NONE])
        );
        $broker = $this->getMockBuilder(Broker::class)->setConstructorArgs([new ProducerConfig()])->onlyMethods(['getTopicsMeta', 'getBrokerIdByTopic', 'getClient', 'invalidateTopics'])->getMock();
        $broker->method('getTopicsMeta')->willReturn([]);
        $broker->method('getBrokerIdByTopic')->willReturn(1);
        $broker->expects($this->exactly(2))->method('getClient')->with(1)->willReturn($client);
        $broker->expects($this->once())->method('invalidateTopics')->with(['topic']);

        $producer = $this->producer($broker, (new ProducerConfig())->setAcks(1)->setProduceRetry(1)->setProduceRetrySleep(0));
        $producer->sendBatch([
            new ProduceMessage('topic', 'zero', null, [], 0),
            new ProduceMessage('topic', 'one', null, [], 1),
        ]);

        // Inspect the requests through the broker response path: only partition 1 survives the
        // first response, so the second ProduceRequest must not resend partition 0.
        $this->assertCount(2, $requests);
        $this->assertCount(2, $requests[0]->getTopics()[0]->getPartitions());
        $this->assertCount(1, $requests[1]->getTopics()[0]->getPartitions());
        $this->assertSame(1, $requests[1]->getTopics()[0]->getPartitions()[0]->getPartitionIndex());
    }

    public function testTransportFailureClosesAndReportsUnknownOutcome(): void
    {
        $error  = new SocketException('closed');
        $client = $this->createMock(ClientInterface::class);
        $client->method('send')->willThrowException($error);
        $client->expects($this->once())->method('close');
        $broker = $this->getMockBuilder(Broker::class)->setConstructorArgs([new ProducerConfig()])->onlyMethods(['getTopicsMeta', 'getBrokerIdByTopic', 'getClient', 'invalidateTopics'])->getMock();
        $broker->method('getTopicsMeta')->willReturn([]);
        $broker->method('getBrokerIdByTopic')->willReturn(1);
        $broker->method('getClient')->willReturn($client);
        // A failed connection must invalidate cached metadata so the next send resolves the leader again.
        $broker->expects($this->once())->method('invalidateTopics')->with(['topic']);

        $producer = $this->producer($broker, (new ProducerConfig())->setAcks(1));
        try {
            $producer->send('topic', 'value', null, [], 0);
            $this->fail('a transport failure must not be reported as a successful produce');
        } catch (ProduceException $exception) {
            $this->assertSame($error, $exception->getPrevious());
            $this->assertStringContainsString('may have appended', $exception->getMessage());
        }
    }

    public function testNumericTopicNameIsEncodedAsAString(): void
    {
        $client = $this->createMock(ClientInterface::class);
        $client->method('send')->willReturnCallback(function (ProduceRequest $request): int {
            $this->assertSame('98656404', $request->getTopics()[0]->getName());

            return 1;
        });
        $client->method('recv')->willReturn($this->produceResponse([0 => ErrorCode::NONE], '98656404'));
        $broker = $this->getMockBuilder(Broker::class)->setConstructorArgs([new ProducerConfig()])->onlyMethods(['getTopicsMeta', 'getBrokerIdByTopic', 'getClient'])->getMock();
        $broker->method('getTopicsMeta')->willReturn([]);
        $broker->method('getBrokerIdByTopic')->willReturn(1);
        $broker->method('getClient')->willReturn($client);

        $producer = $this->producer($broker, (new ProducerConfig())->setAcks(1));
        $producer->send('98656404', 'value', null, [], 0);
        $this->addToAssertionCount(1);
    }

    private function producer(Broker $broker, ProducerConfig $config): Producer
    {
        $producer = (new \ReflectionClass(Producer::class))->newInstanceWithoutConstructor();
        foreach (['broker' => $broker, 'config' => $config] as $name => $value) {
            $property = new \ReflectionProperty(Producer::class, $name);
            $property->setAccessible(true);
            $property->setValue($producer, $value);
        }

        return $producer;
    }

    /**
     * @param array<int, int> $errors
     */
    private function produceResponse(array $errors, string $topic = 'topic'): ProduceResponse
    {
        $partitions = [];
        foreach ($errors as $partition => $error) {
            $partitions[] = (new PartitionProduceResponse())->setPartitionIndex($partition)->setErrorCode($error);
        }

        return (new ProduceResponse())->setResponses([
            (new TopicProduceResponse())->setName($topic)->setPartitions($partitions),
        ]);
    }
}
