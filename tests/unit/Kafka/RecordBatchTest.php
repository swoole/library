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

use Swoole\Kafka\Exception\CRC32Exception;
use Swoole\Kafka\Protocol\RecordBatch\Record;
use Swoole\Kafka\Protocol\RecordBatch\RecordBatch;
use Swoole\Kafka\Protocol\Type\Int32;
use Swoole\Tests\TestCase;

/**
 * @internal
 * @covers \Swoole\Kafka\Protocol\RecordBatch\Record
 * @covers \Swoole\Kafka\Protocol\RecordBatch\RecordBatch
 */
class RecordBatchTest extends TestCase
{
    public function testOneFetchPayloadWithTwoBatchesReturnsBothRecords(): void
    {
        $body = self::batch(0, [0 => 'one']) . self::batch(1, [0 => 'two']);
        $size = 0;

        $decoded = self::decode($body, $size);

        $this->assertSame(['one', 'two'], self::values($decoded));
        $this->assertSame([0, 1], self::offsets($decoded));
        $this->assertSame(2, $decoded->getNextOffset());
        $this->assertSame(4 + \strlen($body), $size);
    }

    public function testRecordsKeepTheirAbsoluteOffsetsAcrossBatches(): void
    {
        $body = self::batch(10, [0 => 'a', 2 => 'b']) . self::batch(20, [1 => 'c', 4 => 'd']);

        $decoded = self::decode($body);

        $this->assertSame(['a', 'b', 'c', 'd'], self::values($decoded));
        $this->assertSame([10, 12, 21, 24], self::offsets($decoded));
        $this->assertSame(25, $decoded->getNextOffset());
    }

    public function testTruncatedTailKeepsTheCompletePrefix(): void
    {
        $complete = self::batch(5, [0 => 'complete']);
        $tail     = self::batch(6, [0 => 'partial']);
        foreach ([10, 20] as $tailLength) {
            $body  = $complete . substr($tail, 0, $tailLength);
            $size  = 0;
            $batch = self::decode($body, $size);

            $this->assertSame(['complete'], self::values($batch));
            $this->assertSame([5], self::offsets($batch));
            $this->assertSame(6, $batch->getNextOffset());
            $this->assertTrue($batch->isTruncated());
            $this->assertSame(4 + \strlen($body), $size);
        }
    }

    public function testPartialOnlyBatchDoesNotThrowOrInventProgress(): void
    {
        $batch = self::decode(substr(self::batch(9, [0 => 'partial']), 0, 20));

        $this->assertSame([], $batch->getRecords());
        $this->assertNull($batch->getNextOffset());
        $this->assertTrue($batch->isTruncated());
    }

    public function testControlBatchesAdvanceOffsetWithoutDeliveringMarkers(): void
    {
        $control = self::batch(0, [0 => 'commit'], true);
        $normal  = self::batch(1, [0 => 'data']);

        $batch = self::decode($control . $normal);

        $this->assertSame(['data'], self::values($batch));
        $this->assertSame([1], self::offsets($batch));
        $this->assertSame(2, $batch->getNextOffset());

        $controlOnly = self::decode($control);
        $this->assertSame([], $controlOnly->getRecords());
        $this->assertSame(1, $controlOnly->getNextOffset());
    }

    public function testNullAndEmptyKeyValueRemainDistinct(): void
    {
        $batch   = self::decode(self::batch(0, [0 => null]) . self::batch(1, [0 => '']));
        $records = $batch->getRecords();

        $this->assertNull($records[0]->getKey());
        $this->assertNull($records[0]->getValue());
        $this->assertSame('', $records[1]->getKey());
        $this->assertSame('', $records[1]->getValue());
    }

    public function testMalformedBatchLengthRemainsFatal(): void
    {
        $body = self::batch(0, [0 => 'data']);
        $body = substr_replace($body, Int32::pack(0), 8, 4);

        $this->expectException(CRC32Exception::class);
        self::decode($body);
    }

    public function testCompleteBatchWithBadCrcRemainsFatal(): void
    {
        $body        = self::batch(0, [0 => 'data']);
        $last        = \strlen($body) - 1;
        $body[$last] = $body[$last] ^ "\x01";

        $this->expectException(CRC32Exception::class);
        self::decode($body);
    }

    /**
     * @param array<int, string|null> $records
     */
    private static function batch(int $baseOffset, array $records, bool $control = false): string
    {
        $items = [];
        foreach ($records as $delta => $value) {
            $items[] = (new Record())->setOffsetDelta($delta)->setKey($value)->setValue($value);
        }
        $batch = (new RecordBatch())->setBaseOffset($baseOffset)->setLastOffsetDelta(max(array_keys($records)))->setRecords($items);
        $batch->getAttributes()->setIsControlBatch($control);

        // RecordBatch::pack() includes the outer records-field length used by Fetch.
        return substr($batch->pack(), 4);
    }

    private static function decode(string $body, ?int &$size = null): RecordBatch
    {
        $batch = new RecordBatch();
        $batch->unpack(Int32::pack(\strlen($body)) . $body, $size);

        return $batch;
    }

    /**
     * @return string[]
     */
    private static function values(RecordBatch $batch): array
    {
        return array_map(static fn (Record $record): ?string => $record->getValue(), $batch->getRecords());
    }

    /**
     * @return int[]
     */
    private static function offsets(RecordBatch $batch): array
    {
        return array_map(static fn (Record $record): ?int => $record->getOffset(), $batch->getRecords());
    }
}
