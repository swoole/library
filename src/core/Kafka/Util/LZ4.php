<?php
/**
 * This file is part of Swoole.
 *
 * @link     https://www.swoole.com
 * @contact  team@swoole.com
 * @license  https://github.com/swoole/library/blob/master/LICENSE
 */

declare(strict_types=1);

namespace Swoole\Kafka\Util;

use Swoole\Kafka\Protocol\ProtocolUtil;

/**
 * LZ4 frame format used by Kafka record batches.
 *
 * @see https://github.com/lz4/lz4/blob/master/doc/lz4_Frame_format.md
 */
class LZ4
{
    public const LZ4_MAGIC = 0x184D2204;

    public const BLOCK_MAX_SIZE_64KB = 4;

    public const BLOCK_MAX_SIZE_256KB = 5;

    public const BLOCK_MAX_SIZE_1MB = 6;

    public const BLOCK_MAX_SIZE_4MB = 7;

    private const BLOCK_SIZES = [
        self::BLOCK_MAX_SIZE_64KB  => 65536,
        self::BLOCK_MAX_SIZE_256KB => 262144,
        self::BLOCK_MAX_SIZE_1MB   => 1048576,
        self::BLOCK_MAX_SIZE_4MB   => 4194304,
    ];

    private function __construct()
    {
    }

    public static function compress(string $data, bool $blockIndep = true, bool $blockChecksum = false, bool $contentSize = false, bool $contentChecksum = true, bool $dictID = false, int $blockMaxSize = self::BLOCK_MAX_SIZE_4MB): string
    {
        if (!\function_exists('lz4_compress')) {
            throw new \RuntimeException('Please install and enable lz4 extension first: https://github.com/kjdev/php-ext-lz4');
        }
        if (!$blockIndep) {
            throw new \RuntimeException('Dependent LZ4 blocks are not supported by the raw block codec');
        }
        $maxBytes = self::BLOCK_SIZES[$blockMaxSize] ?? null;
        if ($maxBytes === null) {
            throw new \InvalidArgumentException(sprintf('Invalid LZ4 block size id %d', $blockMaxSize));
        }
        $hash = new \exussum12\xxhash\V32();

        $result = pack('V', self::LZ4_MAGIC);
        $flg    = 0x40 | 0x20; // version 1, independent blocks
        if ($blockChecksum) {
            $flg |= 0x10;
        }
        if ($contentSize) {
            $flg |= 0x08;
        }
        if ($contentChecksum) {
            $flg |= 0x04;
        }
        if ($dictID) {
            $flg |= 0x01;
        }
        $descriptor = \chr($flg) . \chr($blockMaxSize << 4);
        if ($contentSize) {
            $descriptor .= pack('P', \strlen($data));
        }
        if ($dictID) {
            $descriptor .= pack('V', 0);
        }
        $result .= $descriptor . \chr((self::checksum($hash, $descriptor) >> 8) & 0xFF);

        $length = \strlen($data);
        for ($offset = 0; $offset < $length; $offset += $maxBytes) {
            $chunk = substr($data, $offset, $maxBytes);
            // Respect the block size declared in BD instead of emitting one oversized block.
            $block = lz4_compress($chunk);
            if ($block === false) {
                throw new \RuntimeException('LZ4 compression failed');
            }
            $block = substr($block, 4); // php-ext-lz4 prefixes the raw input length.
            if (\strlen($block) >= \strlen($chunk)) {
                $block = $chunk;
                $size  = 0x80000000 | \strlen($chunk); // bit31 marks an uncompressed block.
            } else {
                $size = \strlen($block);
            }
            $result .= pack('V', $size) . $block;
            if ($blockChecksum) {
                $result .= pack('V', self::checksum($hash, $block));
            }
        }

        $result .= pack('V', 0);
        if ($contentChecksum) {
            $result .= pack('V', self::checksum($hash, $data));
        }

        return $result;
    }

    public static function uncompress(string $data, bool $precedingSize = false): string
    {
        $position     = 0;
        $length       = \strlen($data);
        $expectedSize = null;
        if ($precedingSize) {
            $expectedSize = self::readUint32($data, $position, $length);
        }
        if (self::readUint32($data, $position, $length) !== self::LZ4_MAGIC) {
            throw new \RuntimeException('Invalid LZ4 magic');
        }

        $descriptorStart = $position;
        $flg             = self::readByte($data, $position, $length);
        if (($flg >> 6) !== 1 || ($flg & 0x02) !== 0) {
            throw new \RuntimeException('Unsupported LZ4 frame flags');
        }
        if (($flg & 0x20) === 0) {
            throw new \RuntimeException('Dependent LZ4 blocks are not supported');
        }
        $blockChecksum   = ($flg & 0x10) !== 0;
        $hasContentSize  = ($flg & 0x08) !== 0;
        $contentChecksum = ($flg & 0x04) !== 0;
        $dictID          = ($flg & 0x01) !== 0;

        $bd          = self::readByte($data, $position, $length);
        $blockSizeId = ($bd >> 4) & 0x07;
        if (($bd & 0x8F) !== 0 || !isset(self::BLOCK_SIZES[$blockSizeId])) {
            throw new \RuntimeException('Invalid LZ4 block descriptor');
        }
        $maxBytes = self::BLOCK_SIZES[$blockSizeId];
        if ($hasContentSize) {
            if ($length - $position < 8) {
                throw new \RuntimeException('Truncated LZ4 content size');
            }
            $expectedSize = unpack('P', substr($data, $position, 8))[1];
            $position += 8;
        }
        if ($dictID) {
            self::readUint32($data, $position, $length);
        }

        $descriptor = substr($data, $descriptorStart, $position - $descriptorStart);
        $hc         = self::readByte($data, $position, $length);
        $hash       = new \exussum12\xxhash\V32();
        if ($hc !== ((self::checksum($hash, $descriptor) >> 8) & 0xFF)) {
            throw new \RuntimeException('Header checksum is invalid');
        }

        $result = '';
        while (true) {
            $blockSize = self::readUint32($data, $position, $length);
            if ($blockSize === 0) {
                break;
            }
            $raw       = ($blockSize & 0x80000000) !== 0;
            $blockSize &= 0x7FFFFFFF;
            if ($blockSize > $maxBytes || $blockSize > $length - $position) {
                throw new \RuntimeException('Invalid or truncated LZ4 block');
            }
            $block = substr($data, $position, $blockSize);
            $position += $blockSize;
            if ($blockChecksum) {
                $check = self::readUint32($data, $position, $length);
                if ($check !== self::checksum($hash, $block)) {
                    throw new \RuntimeException('Block checksum was invalid');
                }
            }

            if ($raw) {
                $result .= $block;
                continue;
            }
            if (!\function_exists('lz4_uncompress')) {
                throw new \RuntimeException('Please install and enable lz4 extension first: https://github.com/kjdev/php-ext-lz4');
            }
            // php-ext-lz4 forces offset=4 when max_size > 0 and offset=0. A dummy
            // byte with offset=1 keeps compatibility without discarding raw block data.
            $decompressed = lz4_uncompress("\0" . $block, $maxBytes, 1);
            if ($decompressed === false || \strlen($decompressed) > $maxBytes) {
                throw new \RuntimeException('LZ4 block decompression failed');
            }
            $result .= $decompressed;
        }

        if ($contentChecksum) {
            $check = self::readUint32($data, $position, $length);
            if ($check !== self::checksum($hash, $result)) {
                throw new \RuntimeException('Decompressed data is corrupted');
            }
        }
        if ($position !== $length) {
            throw new \RuntimeException('Unexpected trailing LZ4 frame data');
        }
        if ($expectedSize !== null && $expectedSize !== \strlen($result)) {
            throw new \RuntimeException('Preceding decompressed size does not match');
        }

        return $result;
    }

    private static function readByte(string $data, int &$position, int $length): int
    {
        if ($position >= $length) {
            throw new \RuntimeException('Truncated LZ4 frame');
        }

        return \ord($data[$position++]);
    }

    private static function readUint32(string $data, int &$position, int $length): int
    {
        if ($length - $position < 4) {
            throw new \RuntimeException('Truncated LZ4 frame');
        }
        $value = unpack('V', substr($data, $position, 4))[1];
        $position += 4;

        return $value;
    }

    private static function checksum(\exussum12\xxhash\V32 $hash, string $data): int
    {
        return ProtocolUtil::uint32((int) base_convert($hash->hash($data), 16, 10));
    }
}
