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
use Swoole\Kafka\Consumer\OffsetManager;
use Swoole\Kafka\Exception\KafkaErrorException;
use Swoole\Kafka\Protocol\ErrorCode;
use Swoole\Kafka\Protocol\OffsetCommit\OffsetCommitResponse;
use Swoole\Kafka\Protocol\OffsetCommit\OffsetCommitResponsePartition;
use Swoole\Kafka\Protocol\OffsetCommit\OffsetCommitResponseTopic;
use Swoole\Tests\TestCase;

/**
 * @internal
 * @covers \Swoole\Kafka\Consumer\OffsetManager
 */
class OffsetManagerTest extends TestCase
{
    public function testOutOfOrderAcknowledgmentsCommitOnlyThePrefix(): void
    {
        $manager = $this->manager(0);
        foreach ([0, 1, 2, 3, 4] as $offset) {
            $manager->trackConsumedOffset(0, $offset);
        }

        $this->assertSame(0, $manager->ackOffset(0, 2));
        $this->assertSame(1, $manager->ackOffset(0, 0));
        $this->assertSame(1, $manager->ackOffset(0, 4));
        $this->assertSame(3, $manager->ackOffset(0, 1));
        $this->assertSame(5, $manager->ackOffset(0, 3));
        $this->assertSame(5, $manager->getCommitOffset(0));
    }

    public function testAcknowledgmentsDoNotRequireContiguousOffsets(): void
    {
        $manager = $this->manager(5);
        foreach ([5, 7, 9] as $offset) {
            $manager->trackConsumedOffset(0, $offset);
        }

        $this->assertSame(5, $manager->ackOffset(0, 9));
        $this->assertSame(6, $manager->ackOffset(0, 5));
        $this->assertSame(10, $manager->ackOffset(0, 7));
        // A stale duplicate cannot move either position backwards.
        $this->assertSame(10, $manager->ackOffset(0, 5));
        $this->assertSame(10, $manager->getCommitOffset(0));
    }

    public function testFetchProgressDoesNotChangeTheCommitPosition(): void
    {
        $manager = $this->manager(5);
        $manager->advanceFetchOffset(0, 10);
        $manager->advanceFetchOffset(0, 8);

        $this->assertSame(10, $manager->getFetchOffset(0));
        $this->assertSame(5, $manager->getCommitOffset(0));
    }

    public function testAnOffsetThatWasNotDeliveredCannotBeAcknowledged(): void
    {
        $manager = $this->manager(0);
        $manager->trackConsumedOffset(0, 1);

        $this->expectException(\RuntimeException::class);
        $manager->ackOffset(0, 0);
    }

    public function testCommitRetriesTransientErrorsBeforeSucceeding(): void
    {
        $client = $this->createMock(ClientInterface::class);
        $client->expects($this->exactly(2))->method('sendRecv')->willReturnOnConsecutiveCalls(
            $this->commitResponse(ErrorCode::COORDINATOR_LOAD_IN_PROGRESS),
            $this->commitResponse(ErrorCode::NONE)
        );
        $manager = $this->networkManager($client);
        $manager->saveOffsets(0, 1);
        $this->addToAssertionCount(1);
    }

    public function testCommitThrowsAfterTransientRetriesAreExhausted(): void
    {
        $client = $this->createMock(ClientInterface::class);
        $client->expects($this->exactly(2))->method('sendRecv')->willReturn($this->commitResponse(ErrorCode::COORDINATOR_LOAD_IN_PROGRESS));
        $manager = $this->networkManager($client);

        try {
            $manager->saveOffsets(0, 1);
            $this->fail('an exhausted commit must not return as though it succeeded');
        } catch (KafkaErrorException $exception) {
            $this->assertSame(ErrorCode::COORDINATOR_LOAD_IN_PROGRESS, $exception->getCode());
        }
    }

    private function networkManager(ClientInterface $client): OffsetManager
    {
        $broker = $this->createMock(Broker::class);
        $broker->method('getClientByBrokerId')->with(1)->willReturn($client);
        $broker->method('getConfig')->willReturn((new ConsumerConfig())->setGroupRetrySleep(0));
        $manager = new OffsetManager($broker, 1, 'topic', [0], 'group', null, 'member', 1);
        foreach (['offsets', 'commitOffsets'] as $name) {
            $property = new \ReflectionProperty(OffsetManager::class, $name);
            $property->setAccessible(true);
            $property->setValue($manager, [0 => 0]);
        }

        return $manager;
    }

    private function commitResponse(int $errorCode): OffsetCommitResponse
    {
        return (new OffsetCommitResponse())->setTopics([
            (new OffsetCommitResponseTopic())->setName('topic')->setPartitions([
                (new OffsetCommitResponsePartition())->setPartitionIndex(0)->setErrorCode($errorCode),
            ]),
        ]);
    }

    private function manager(int $offset): OffsetManager
    {
        $manager = new OffsetManager(new Broker(new ConsumerConfig()), -1, 'topic', [0], '', null, '', -1);
        foreach (['offsets', 'commitOffsets'] as $name) {
            $property = new \ReflectionProperty(OffsetManager::class, $name);
            $property->setAccessible(true);
            $property->setValue($manager, [0 => $offset]);
        }

        return $manager;
    }
}
