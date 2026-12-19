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

use Swoole\Kafka\Protocol\RecordBatch\Enum\Compression;
use Swoole\Kafka\Protocol\RecordBatch\Record;
use Swoole\Kafka\Protocol\RecordBatch\RecordBatch;
use Swoole\Kafka\Util\LZ4;
use Swoole\Kafka\Util\Snappy;
use Swoole\Tests\TestCase;

/**
 * @internal
 * @covers \Swoole\Kafka\Util\LZ4
 * @covers \Swoole\Kafka\Util\Snappy
 */
class CompressionTest extends TestCase
{
    public function testLz4DecodesAnIndependentlyGeneratedFrame(): void
    {
        $this->requireLz4();
        $frame = hex2bin('04224d186040820f0000005f68656c6c6f0500155068656c6c6f00000000');

        $this->assertSame(str_repeat('hello', 10), LZ4::uncompress($frame));
    }

    public function testLz4DecodesAnUncompressedBlock(): void
    {
        $frame = hex2bin('04224d186040820300008061626300000000');

        $this->assertSame('abc', LZ4::uncompress($frame));
    }

    public function testLz4RoundTripRespectsTheDeclaredBlockSize(): void
    {
        $this->requireLz4();
        $data  = random_bytes(70000);
        $frame = LZ4::compress($data, true, true, true, true, false, LZ4::BLOCK_MAX_SIZE_64KB);

        $this->assertSame($data, LZ4::uncompress($frame));
    }

    public function testLz4MarksIncompressibleBlocksWithBit31(): void
    {
        $this->requireLz4();
        $frame = LZ4::compress(random_bytes(64));
        $size  = unpack('V', substr($frame, 7, 4))[1];

        $this->assertSame(0x80000000, $size & 0x80000000);
        $this->assertSame(64, $size & 0x7FFFFFFF);
    }

    public function testLz4RejectsTruncatedFrames(): void
    {
        $frame = hex2bin('04224d186040820300008061626300000000');

        $this->expectException(\RuntimeException::class);
        LZ4::uncompress(substr($frame, 0, -5));
    }

    public function testLz4RejectsReservedBlockDescriptorBits(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Invalid LZ4 block descriptor');
        LZ4::uncompress(hex2bin('04224d1860c08200000000'));
    }

    public function testLz4RecordBatchRoundTrip(): void
    {
        $this->requireLz4();
        $this->assertRecordBatchRoundTrip(Compression::LZ4);
    }

    public function testSnappyDecodesXerialSingleAndMultipleBlocks(): void
    {
        $this->requireSnappy();
        $single = hex2bin('82534e4150505900000000010000000100000007051068656c6c6f');
        $double = $single . hex2bin('00000007051068656c6c6f');

        $this->assertSame('hello', Snappy::uncompress($single));
        $this->assertSame('hellohello', Snappy::uncompress($double));
        $this->assertSame('hello', Snappy::uncompress(hex2bin('051068656c6c6f')));
        $this->assertSame(bin2hex($single), bin2hex(Snappy::compress('hello')));
    }

    public function testSnappyRecordBatchRoundTrip(): void
    {
        $this->requireSnappy();
        $this->assertRecordBatchRoundTrip(Compression::SNAPPY);
    }

    public function testSnappyRejectsTruncatedXerialBlocks(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Invalid or truncated xerial Snappy block');
        Snappy::uncompress(hex2bin('82534e41505059000000000100000001000000070510'));
    }

    private function assertRecordBatchRoundTrip(int $codec): void
    {
        $batch = (new RecordBatch())->setBaseOffset(4)->setLastOffsetDelta(0)->setRecords([
            (new Record())->setOffsetDelta(0)->setKey('key')->setValue('value'),
        ]);
        $batch->getAttributes()->setCompression($codec);
        $decoded = new RecordBatch();
        $decoded->unpack($batch->pack());

        $this->assertSame('value', $decoded->getRecords()[0]->getValue());
        $this->assertSame(4, $decoded->getRecords()[0]->getOffset());
    }

    private function requireLz4(): void
    {
        if (!\function_exists('lz4_uncompress')) {
            $this->markTestSkipped('ext-lz4 is not installed');
        }
    }

    private function requireSnappy(): void
    {
        if (!\function_exists('snappy_uncompress')) {
            $this->markTestSkipped('ext-snappy is not installed');
        }
    }
}
