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
use Swoole\Kafka\Consumer\Consumer;
use Swoole\Kafka\Consumer\ConsumerConfig;
use Swoole\Kafka\Consumer\OffsetManager;
use Swoole\Kafka\Exception\ConnectionException;
use Swoole\Kafka\Exception\KafkaErrorException;
use Swoole\Kafka\Group\Struct\ConsumerGroupMemberAssignment;
use Swoole\Kafka\Group\Struct\ConsumerGroupTopic;
use Swoole\Kafka\Protocol\ErrorCode;
use Swoole\Kafka\Protocol\Fetch\FetchablePartitionResponse;
use Swoole\Kafka\Protocol\Fetch\FetchableTopicResponse;
use Swoole\Kafka\Protocol\Fetch\FetchRequest;
use Swoole\Kafka\Protocol\Fetch\FetchResponse;
use Swoole\Kafka\Protocol\Metadata\MetadataResponsePartition;
use Swoole\Kafka\Protocol\Metadata\MetadataResponseTopic;
use Swoole\Kafka\Protocol\RecordBatch\Record;
use Swoole\Kafka\Protocol\RecordBatch\RecordBatch;
use Swoole\Tests\TestCase;

/**
 * @internal
 * @covers \Swoole\Kafka\Consumer\Consumer
 */
class ConsumerFetchTest extends TestCase
{
    public function testFailedResponseDoesNotAdvanceEarlierPartitions(): void
    {
        $client = $this->createMock(ClientInterface::class);
        $client->method('sendRecv')->willReturn($this->response(ErrorCode::TOPIC_AUTHORIZATION_FAILED));
        $consumer = $this->consumer($client);
        try {
            $consumer->consume();
            $this->fail('The second partition failed');
        } catch (KafkaErrorException $e) {
            $this->assertSame(ErrorCode::TOPIC_AUTHORIZATION_FAILED, $e->getCode());
        }
        $this->assertSame(0, $consumer->getOffsetManager('topic')->getFetchOffset(0));
    }

    public function testRetryKeepsUnpublishedOffsets(): void
    {
        $client    = $this->createMock(ClientInterface::class);
        $positions = [];
        $client->expects($this->exactly(2))->method('sendRecv')->willReturnCallback(function (FetchRequest $request) use (&$positions): FetchResponse {
            $positions[] = $request->getTopics()[0]->getFetchPartitions()[0]->getFetchOffset();

            return $this->response(\count($positions) === 1 ? ErrorCode::NOT_LEADER_OR_FOLLOWER : ErrorCode::NONE);
        });
        $consumer = $this->consumer($client);
        $message  = $consumer->consume();
        $this->assertSame([0, 0], $positions);
        $this->assertSame(0, $message->getOffset());
        $manager = $consumer->getOffsetManager('topic');
        $this->assertSame(1, $manager->getFetchOffset(0));
        $this->assertSame(0, $manager->getCommitOffset(0));
        $consumer->ack($message);
        $this->assertSame(1, $manager->getCommitOffset(0));
    }

    public function testCallbackConnectionErrorIsNotRetriedAsAFetch(): void
    {
        $client = $this->createMock(ClientInterface::class);
        $client->method('sendRecv')->willReturn($this->response(ErrorCode::NONE));
        $consumer = $this->consumer($client);
        (new \ReflectionProperty(Consumer::class, 'consumeCallback'))->setValue($consumer, static function () use ($consumer): void {
            $consumer->stop();
            throw new ConnectionException('Downstream producer unavailable');
        });

        $this->expectException(ConnectionException::class);
        $consumer->start();
    }

    private function consumer(ClientInterface $client): Consumer
    {
        $config = (new ConsumerConfig())->setTopic('topic')->setGroupRetry(1)->setGroupRetrySleep(0);
        $broker = $this->createMock(Broker::class);
        $broker->method('getClient')->willReturn($client);
        $broker->method('getTopicsMeta')->willReturn([(new MetadataResponseTopic())->setName('topic')->setPartitions([
            (new MetadataResponsePartition())->setPartitionIndex(0)->setLeaderId(1),
            (new MetadataResponsePartition())->setPartitionIndex(1)->setLeaderId(1),
        ])]);
        $manager = new OffsetManager($broker, -1, 'topic', [0, 1], '', null, '', -1);
        foreach (['offsets', 'commitOffsets'] as $name) {
            (new \ReflectionProperty(OffsetManager::class, $name))->setValue($manager, [0, 0]);
        }
        $consumer = (new \ReflectionClass(Consumer::class))->newInstanceWithoutConstructor();
        foreach ([
            'config'                        => $config,
            'broker'                        => $broker,
            'manualAssignment'              => true,
            'offsetManagers'                => ['topic' => $manager],
            'fetchOptions'                  => [1 => ['topic' => [0, 1]]],
            'consumerGroupMemberAssignment' => (new ConsumerGroupMemberAssignment())->setTopics([
                (new ConsumerGroupTopic())->setTopicName('topic')->setPartitions([0, 1]),
            ]),
        ] as $name => $value) {
            (new \ReflectionProperty(Consumer::class, $name))->setValue($consumer, $value);
        }

        return $consumer;
    }

    private function response(int $secondError): FetchResponse
    {
        $batch = (new RecordBatch())->setBaseOffset(0)->setLastOffsetDelta(0)->setRecords([
            (new Record())->setOffsetDelta(0)->setValue('first'),
        ]);
        $records = new RecordBatch();
        $records->unpack($batch->pack());

        return (new FetchResponse())->setTopics([(new FetchableTopicResponse())->setName('topic')->setPartitions([
            (new FetchablePartitionResponse())->setPartitionIndex(0)->setRecords($records),
            (new FetchablePartitionResponse())->setPartitionIndex(1)->setErrorCode($secondError)->setRecords(new RecordBatch()),
        ])]);
    }
}
