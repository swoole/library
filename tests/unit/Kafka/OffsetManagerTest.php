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
use Swoole\Kafka\Consumer\ConsumerConfig;
use Swoole\Kafka\Consumer\OffsetManager;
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
