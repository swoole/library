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

/**
 * Kafka's xerial snappy-java stream framing, not the Google Snappy framed format.
 */
class Snappy
{
    private const XERIAL_HEADER = "\x82SNAPPY\x00\x00\x00\x00\x01\x00\x00\x00\x01";

    private const CHUNK_SIZE = 32768;

    private function __construct()
    {
    }

    public static function compress(string $data): string
    {
        if (!\function_exists('snappy_compress')) {
            throw new \RuntimeException('Please install and enable snappy extension first: https://github.com/kjdev/php-ext-snappy');
        }

        $result = self::XERIAL_HEADER;
        for ($offset = 0, $length = \strlen($data); $offset < $length; $offset += self::CHUNK_SIZE) {
            $block = snappy_compress(substr($data, $offset, self::CHUNK_SIZE));
            if ($block === false) {
                throw new \RuntimeException('Snappy compression failed');
            }
            $result .= pack('N', \strlen($block)) . $block;
        }

        return $result;
    }

    public static function uncompress(string $data): string
    {
        if (!\function_exists('snappy_uncompress')) {
            throw new \RuntimeException('Please install and enable snappy extension first: https://github.com/kjdev/php-ext-snappy');
        }
        if (!str_starts_with($data, self::XERIAL_HEADER)) {
            // xerial readers also accept a headerless raw block; retain compatibility with
            // older producers while emitting only the standard xerial form below.
            $result = snappy_uncompress($data);
            if ($result === false) {
                throw new \RuntimeException('Raw Snappy block decompression failed');
            }

            return $result;
        }

        $result = '';
        $offset = 0;
        $length = \strlen($data);
        while ($offset < $length) {
            if ($length - $offset >= 16 && substr($data, $offset, 16) === self::XERIAL_HEADER) {
                // xerial permits concatenated streams with the header repeated between chunks.
                $offset += 16;
                continue;
            }
            if ($length - $offset < 4) {
                throw new \RuntimeException('Truncated xerial Snappy block length');
            }
            $blockLength = unpack('N', substr($data, $offset, 4))[1];
            $offset += 4;
            if ($blockLength <= 0 || $blockLength > $length - $offset) {
                throw new \RuntimeException('Invalid or truncated xerial Snappy block');
            }
            $block = snappy_uncompress(substr($data, $offset, $blockLength));
            if ($block === false) {
                throw new \RuntimeException('Xerial Snappy block decompression failed');
            }
            $result .= $block;
            $offset += $blockLength;
        }

        return $result;
    }
}
