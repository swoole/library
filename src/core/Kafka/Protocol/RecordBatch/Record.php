<?php
/**
 * This file is part of Swoole.
 *
 * @link     https://www.swoole.com
 * @contact  team@swoole.com
 * @license  https://github.com/swoole/library/blob/master/LICENSE
 */

declare(strict_types=1);

namespace Swoole\Kafka\Protocol\RecordBatch;

use Swoole\Kafka\Protocol\AbstractStruct;
use Swoole\Kafka\Protocol\Type\Int8;
use Swoole\Kafka\Protocol\Type\VarInt;
use Swoole\Kafka\Protocol\Type\VarIntCompactArray;

class Record extends AbstractStruct
{
    /**
     * @var int
     */
    protected $length = 0;

    /**
     * @var int
     */
    protected $attributes = 0;

    /**
     * @var int
     */
    protected $timestampDelta = 0;

    /**
     * @var int
     */
    protected $offsetDelta = 0;

    /**
     * Absolute broker offset. This is derived while decoding and is not part of the record wire format.
     *
     * @var int|null
     */
    protected $offset;

    /**
     * @var string|null
     */
    protected $key;

    /**
     * @var string|null
     */
    protected $value;

    /**
     * @var RecordHeader[]
     */
    protected $headers = [];

    public function __construct()
    {
    }

    public function getFlexibleVersions(): array
    {
        return [];
    }

    public function pack(int $apiVersion = 0): string
    {
        $data = '';
        $data .= Int8::pack($this->attributes);
        $data .= VarInt::pack($this->timestampDelta);
        $data .= VarInt::pack($this->offsetDelta);
        if ($this->key === null) {
            $data .= VarInt::pack(-1);
        } else {
            $data .= VarInt::pack(\strlen($this->key)) . $this->key;
        }
        if ($this->value === null) {
            $data .= VarInt::pack(-1);
        } else {
            $data .= VarInt::pack(\strlen($this->value)) . $this->value;
        }
        $data .= VarInt::pack(\count($this->headers));
        foreach ($this->headers as $header) {
            $data .= $header->pack($apiVersion);
        }

        $this->length = $length = \strlen($data);

        return VarInt::pack($length) . $data;
    }

    public function unpack(string $data, ?int &$size = null, int $apiVersion = 0): void
    {
        $size = 0;
        if ($data === '') {
            return;
        }
        $this->length = $length = VarInt::unpack($data, $tmpSize);
        $data         = substr($data, $tmpSize);
        $size         = $tmpSize + $length;

        $this->attributes = Int8::unpack($data, $tmpSize);
        $data             = substr($data, $tmpSize);

        $this->timestampDelta = VarInt::unpack($data, $tmpSize);
        $data                 = substr($data, $tmpSize);

        $this->offsetDelta = VarInt::unpack($data, $tmpSize);
        $data              = substr($data, $tmpSize);

        $len = VarInt::unpack($data, $tmpSize);
        if ($len < -1) {
            throw new \RuntimeException(sprintf('Invalid record key length %d', $len));
        }
        // VarInt -1 is null, while zero is a real empty string (not a tombstone).
        $this->key = $len === -1 ? null : substr($data, $tmpSize, $len);
        $data      = substr($data, $tmpSize + max($len, 0));

        $len = VarInt::unpack($data, $tmpSize);
        if ($len < -1) {
            throw new \RuntimeException(sprintf('Invalid record value length %d', $len));
        }
        $this->value = $len === -1 ? null : substr($data, $tmpSize, $len);
        $data        = substr($data, $tmpSize + max($len, 0));

        $this->headers = VarIntCompactArray::unpack($data, $tmpSize, RecordHeader::class) ?? [];
    }

    public function toArray(): array
    {
        $array = [
            'length'         => $this->length,
            'attributes'     => $this->attributes,
            'timestampDelta' => $this->timestampDelta,
            'offsetDelta'    => $this->offsetDelta,
            'key'            => $this->key,
            'value'          => $this->value,
        ];
        $headers = [];
        foreach ($this->headers as $header) {
            $headers[] = $header->toArray();
        }
        $array['headers'] = $headers;

        return $array;
    }

    public function getLength(): int
    {
        return $this->length;
    }

    public function getAttributes(): int
    {
        return $this->attributes;
    }

    public function setAttributes(int $attributes): self
    {
        $this->attributes = $attributes;

        return $this;
    }

    public function getTimestampDelta(): int
    {
        return $this->timestampDelta;
    }

    public function setTimestampDelta(int $timestampDelta): self
    {
        $this->timestampDelta = $timestampDelta;

        return $this;
    }

    public function getOffsetDelta(): int
    {
        return $this->offsetDelta;
    }

    public function setOffsetDelta(int $offsetDelta): self
    {
        $this->offsetDelta = $offsetDelta;

        return $this;
    }

    public function getOffset(): ?int
    {
        return $this->offset;
    }

    public function setOffset(?int $offset): self
    {
        $this->offset = $offset;

        return $this;
    }

    public function getKey(): ?string
    {
        return $this->key;
    }

    public function setKey(?string $key): self
    {
        $this->key = $key;

        return $this;
    }

    public function getValue(): ?string
    {
        return $this->value;
    }

    public function setValue(?string $value): self
    {
        $this->value = $value;

        return $this;
    }

    /**
     * @return RecordHeader[]
     */
    public function getHeaders(): array
    {
        return $this->headers;
    }

    /**
     * @param RecordHeader[] $headers
     */
    public function setHeaders(array $headers): self
    {
        $this->headers = $headers;

        return $this;
    }
}
