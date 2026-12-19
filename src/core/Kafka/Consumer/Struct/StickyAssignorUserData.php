<?php
/**
 * This file is part of Swoole.
 *
 * @link     https://www.swoole.com
 * @contact  team@swoole.com
 * @license  https://github.com/swoole/library/blob/master/LICENSE
 */

declare(strict_types=1);

namespace Swoole\Kafka\Consumer\Struct;

use Swoole\Kafka\Protocol\AbstractStruct;
use Swoole\Kafka\Protocol\Type\ArrayInt32;
use Swoole\Kafka\Protocol\Type\Int16;
use Swoole\Kafka\Protocol\Type\Int32;
use Swoole\Kafka\Protocol\Type\String16;

class StickyAssignorUserData extends AbstractStruct
{
    /**
     * @var TopicPartition[]
     */
    protected $partitions = [];

    /**
     * @var int|null
     */
    protected $generation;

    public function getMaxSupportedVersion(): int
    {
        return 1;
    }

    public function getFlexibleVersions(): array
    {
        return [];
    }

    public function pack(int $apiVersion = 0): string
    {
        $byTopic = [];
        foreach ($this->partitions as $partition) {
            $byTopic[$partition->getTopic()][] = $partition->getPartition();
        }

        // Kafka v0 and v1 both use ARRAY<STRUCT<topic, ARRAY<INT32>>>; v1 appends
        // generation. The singular TopicPartition object is only the algorithm-facing API.
        $data = Int32::pack(\count($byTopic));
        foreach ($byTopic as $topic => $partitions) {
            $data .= String16::pack((string) $topic) . ArrayInt32::pack($partitions, Int32::class);
        }
        if ($apiVersion >= 1) {
            $data .= Int32::pack($this->generation ?? -1);
        }

        return $data;
    }

    public function unpack(string $data, ?int &$size = null, int $apiVersion = 0): void
    {
        // Existing callers do not carry a user-data version. Try the v1 shape first and fall
        // back to v0 only after a complete, bounded parse fails.
        try {
            $this->decode($data, 1);
        } catch (\RuntimeException) {
            $this->decode($data, 0);
        }
        $size = \strlen($data);
    }

    public function toArray(): array
    {
        $partitions = [];
        foreach ($this->partitions as $partition) {
            $partitions[] = $partition->toArray();
        }

        return ['partitions' => $partitions, 'generation' => $this->generation];
    }

    /**
     * @return TopicPartition[]
     */
    public function getPartitions(): array
    {
        return $this->partitions;
    }

    /**
     * @param TopicPartition[] $partitions
     */
    public function setPartitions(array $partitions): self
    {
        $this->partitions = $partitions;

        return $this;
    }

    public function getGeneration(): ?int
    {
        return $this->generation;
    }

    public function setGeneration(?int $generation): self
    {
        $this->generation = $generation;

        return $this;
    }

    private function decode(string $data, int $version): void
    {
        $offset = 0;
        $length = \strlen($data);
        $count  = $this->readInt32($data, $offset, $length);
        if ($count < 0 || $count > ($length - $offset) / 6) {
            throw new \RuntimeException('Invalid sticky user-data topic count');
        }

        $partitions = [];
        for ($i = 0; $i < $count; $i++) {
            if ($length - $offset < 2) {
                throw new \RuntimeException('Truncated sticky user-data topic');
            }
            $topicLength = Int16::unpack(substr($data, $offset, 2), $tmpSize);
            $offset += $tmpSize;
            if ($topicLength < 0 || $topicLength > $length - $offset) {
                throw new \RuntimeException('Invalid sticky user-data topic length');
            }
            $topic  = substr($data, $offset, $topicLength);
            $offset += $topicLength;

            $partitionCount = $this->readInt32($data, $offset, $length);
            if ($partitionCount < 0 || $partitionCount > ($length - $offset) / 4) {
                throw new \RuntimeException('Invalid sticky user-data partition count');
            }
            for ($j = 0; $j < $partitionCount; $j++) {
                $partitions[] = new TopicPartition($topic, $this->readInt32($data, $offset, $length));
            }
        }

        $generation = $version >= 1 ? $this->readInt32($data, $offset, $length) : null;
        if ($offset !== $length) {
            throw new \RuntimeException('Unexpected trailing sticky user data');
        }
        $this->partitions = $partitions;
        $this->generation = $generation;
    }

    private function readInt32(string $data, int &$offset, int $length): int
    {
        if ($length - $offset < 4) {
            throw new \RuntimeException('Truncated sticky user data');
        }
        $value = Int32::unpack(substr($data, $offset, 4), $tmpSize);
        $offset += $tmpSize;

        return $value;
    }
}
