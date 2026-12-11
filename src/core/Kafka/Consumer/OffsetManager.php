<?php
/**
 * This file is part of Swoole.
 *
 * @link     https://www.swoole.com
 * @contact  team@swoole.com
 * @license  https://github.com/swoole/library/blob/master/LICENSE
 */

declare(strict_types=1);

namespace Swoole\Kafka\Consumer;

use Swoole\Kafka\Broker;
use Swoole\Kafka\Protocol\ErrorCode;
use Swoole\Kafka\Protocol\ListOffset\ListOffsetPartition;
use Swoole\Kafka\Protocol\ListOffset\ListOffsetRequest;
use Swoole\Kafka\Protocol\ListOffset\ListOffsetResponse;
use Swoole\Kafka\Protocol\ListOffset\ListOffsetTopic;
use Swoole\Kafka\Protocol\OffsetCommit\OffsetCommitRequest;
use Swoole\Kafka\Protocol\OffsetCommit\OffsetCommitRequestPartition;
use Swoole\Kafka\Protocol\OffsetCommit\OffsetCommitRequestTopic;
use Swoole\Kafka\Protocol\OffsetCommit\OffsetCommitResponse;
use Swoole\Kafka\Protocol\OffsetFetch\OffsetFetchRequest;
use Swoole\Kafka\Protocol\OffsetFetch\OffsetFetchRequestTopic;
use Swoole\Kafka\Protocol\OffsetFetch\OffsetFetchResponse;
use Swoole\Kafka\Util\KafkaUtil;

class OffsetManager
{
    /**
     * @var Broker
     */
    protected $broker;

    /**
     * @var string
     */
    protected $topic;

    /**
     * @var int[]
     */
    protected $partitions;

    /**
     * @var string
     */
    protected $groupId;

    /**
     * @var string|null
     */
    protected $groupInstanceId;

    /**
     * @var string
     */
    protected $memberId;

    /**
     * @var int
     */
    protected $generationId;

    /**
     * offsets map.
     *
     * partition => offset
     *
     * @var int[]
     */
    private $offsets = [];

    /**
     * Next offset after the acknowledged prefix of delivered records for each partition.
     *
     * @var int[]
     */
    private $commitOffsets = [];

    /**
     * Delivered records waiting for acknowledgment, keyed by partition and stored in fetch order.
     *
     * @var array<int, array<int, array{offset: int, acknowledged: bool}>>
     */
    private $deliveredOffsets = [];

    /**
     * @var string[]
     */
    private $metadatas = [];

    /**
     * @var int
     */
    private $coordinatorNodeId;

    public function __construct(Broker $broker, int $coordinatorNodeId, string $topic, array $partitions, string $groupId, ?string $groupInstanceId, string $memberId, int $generationId)
    {
        $this->broker            = $broker;
        $this->coordinatorNodeId = $coordinatorNodeId;
        $this->topic             = $topic;
        $this->partitions        = $partitions;
        $this->groupId           = $groupId;
        $this->groupInstanceId   = $groupInstanceId;
        $this->memberId          = $memberId;
        $this->generationId      = $generationId;
    }

    public function updateOffsets(int $retry = 0): void
    {
        if ($this->partitions === []) {
            $this->offsets = $this->commitOffsets = $this->metadatas = $this->deliveredOffsets = [];
            return;
        }
        $client = $this->broker->getClient($this->coordinatorNodeId);

        $request = new OffsetFetchRequest();
        $request->setGroupId($this->groupId);
        $request->setTopics([
            (new OffsetFetchRequestTopic())->setName($this->topic)->setPartitionIndexes($this->partitions),
        ]);

        /** @var OffsetFetchResponse $response */
        $response = KafkaUtil::retry($client, $request, $retry, 0);

        $metadatas = $offsets = [];
        $missing   = [];
        foreach ($response->getTopics() as $topic) {
            foreach ($topic->getPartitions() as $partition) {
                ErrorCode::check($partition->getErrorCode());
                $partitionIndex             = $partition->getPartitionIndex();
                $metadatas[$partitionIndex] = $partition->getMetadata() ?? '';
                $committed                  = $partition->getCommittedOffset();
                if ($committed < 0) {
                    $missing[]                  = $partitionIndex;
                    $offsets[$partitionIndex]   = 0;
                } else {
                    $offsets[$partitionIndex] = $committed;
                }
            }
        }
        $this->offsets          = $offsets;
        $this->commitOffsets    = $offsets;
        $this->deliveredOffsets = [];
        $this->metadatas        = $metadatas;
        if ($missing !== []) {
            $this->updateListOffsets($missing, $retry);
        }
    }

    public function updateListOffsets(array $partitions, int $retry = 0): void
    {
        $pending   = array_values(array_unique($partitions));
        $lastError = ErrorCode::UNKNOWN_SERVER_ERROR;
        for ($attempt = 0; $attempt <= $retry && $pending !== []; $attempt++) {
            $brokerPartitionMap = [];
            $broker             = $this->broker;
            $topicName          = $this->topic;
            foreach ($pending as $partition) {
                $brokerId = $broker->getBrokerIdByTopic($topicName, $partition);
                if ($brokerId === null || $brokerId < 0) {
                    throw new \RuntimeException(sprintf('Topic %s partition %d has no leader', $topicName, $partition));
                }
                $brokerPartitionMap[$brokerId][] = $partition;
            }

            foreach ($brokerPartitionMap as $brokerId => $brokerPartitions) {
                $topicsMeta      = $broker->getTopicsMeta($topicName);
                $topicPartitions = [];
                foreach ($brokerPartitions as $partition) {
                    $topicPartitions[] = $listOffsetPartition = new ListOffsetPartition();
                    foreach ($topicsMeta as $topicMeta) {
                        if ($topicMeta->getName() === $topicName) {
                            foreach ($topicMeta->getPartitions() as $partitionObject) {
                                if ($partition === $partitionObject->getPartitionIndex()) {
                                    $listOffsetPartition->setCurrentLeaderEpoch($partitionObject->getLeaderEpoch());
                                    break;
                                }
                            }
                            break;
                        }
                    }
                    $listOffsetPartition->setPartitionIndex($partition)->setTimestamp($this->resetTimestamp());
                }
                $request = (new ListOffsetRequest())->setTopics([
                    (new ListOffsetTopic())->setName($topicName)->setPartitions($topicPartitions),
                ]);
                /** @var ListOffsetResponse $response */
                $response = KafkaUtil::retry($broker->getClientByBrokerId($brokerId), $request, 0, 0);
                foreach ($response->getTopics() as $topic) {
                    foreach ($topic->getPartitions() as $partition) {
                        $partitionIndex = $partition->getPartitionIndex();
                        $errorCode      = $partition->getErrorCode();
                        if (ErrorCode::success($errorCode)) {
                            $this->offsets[$partitionIndex]          = $partition->getOffset();
                            $this->commitOffsets[$partitionIndex]    = $partition->getOffset();
                            $this->deliveredOffsets[$partitionIndex] = [];
                            $pending                                 = array_values(array_diff($pending, [$partitionIndex]));
                            continue;
                        }
                        // An error response has no usable offset; never persist its default -1.
                        $lastError = $errorCode;
                        if (!ErrorCode::canRetry($errorCode)) {
                            ErrorCode::check($errorCode);
                        }
                    }
                }
            }

            if ($pending !== [] && $attempt < $retry) {
                $broker->invalidateTopics([$topicName]);
                KafkaUtil::sleep($this->broker->getConfig()->getGroupRetrySleep());
            }
        }
        if ($pending !== []) {
            ErrorCode::check($lastError);
        }
    }

    public function getBroker(): Broker
    {
        return $this->broker;
    }

    public function getTopic(): string
    {
        return $this->topic;
    }

    /**
     * @return int[]
     */
    public function getPartitions(): array
    {
        return $this->partitions;
    }

    /**
     * @return int[]
     */
    public function getOffsets(): array
    {
        return $this->offsets;
    }

    public function getGroupInstanceId(): ?string
    {
        return $this->groupInstanceId;
    }

    public function getMemberId(): string
    {
        return $this->memberId;
    }

    public function setCoordinatorNodeId(int $coordinatorNodeId): void
    {
        $this->coordinatorNodeId = $coordinatorNodeId;
    }

    public function restoreCommitOffset(int $partition, int $offset): void
    {
        // Rejoin fetches the broker's older committed position. Preserve an ack that is being
        // retried with the new generation without skipping over unacknowledged local records.
        $this->commitOffsets[$partition] = max($this->getCommitOffset($partition), $offset);
    }

    public function getFetchOffset(int $partition): int
    {
        if (!isset($this->offsets[$partition])) {
            throw new \RuntimeException(sprintf('Partition %s does not exists', $partition));
        }

        return $this->offsets[$partition];
    }

    public function getCommitOffset(int $partition): int
    {
        if (!isset($this->commitOffsets[$partition])) {
            throw new \RuntimeException(sprintf('Partition %s does not exists', $partition));
        }

        return $this->commitOffsets[$partition];
    }

    public function advanceFetchOffset(int $partition, int $nextOffset): void
    {
        // Complete batches may contain control records or compacted gaps, so their next offset
        // advances the fetch position without acknowledging any application message.
        $this->offsets[$partition] = max($this->getFetchOffset($partition), $nextOffset);
    }

    public function trackConsumedOffset(int $partition, int $offset): void
    {
        $commitOffset = $this->getCommitOffset($partition);
        if ($offset < $commitOffset) {
            return;
        }
        foreach ($this->deliveredOffsets[$partition] ?? [] as $delivered) {
            if ($delivered['offset'] === $offset) {
                return;
            }
        }
        $this->deliveredOffsets[$partition][] = ['offset' => $offset, 'acknowledged' => false];
    }

    public function ackOffset(int $partition, int $offset): int
    {
        $commitOffset = $this->getCommitOffset($partition);
        if ($offset < $commitOffset) {
            return $commitOffset;
        }

        $found = false;
        foreach ($this->deliveredOffsets[$partition] ?? [] as $index => $delivered) {
            if ($delivered['offset'] === $offset) {
                $this->deliveredOffsets[$partition][$index]['acknowledged'] = true;
                $found                                                      = true;
                break;
            }
        }
        if (!$found) {
            throw new \RuntimeException(sprintf('Offset %d has not been consumed from partition %d', $offset, $partition));
        }

        // Commit only the acknowledged prefix. Out-of-order completion must not skip an earlier
        // record, and offset gaps do not require numeric offset + 1 contiguity.
        while (($this->deliveredOffsets[$partition][0]['acknowledged'] ?? false) === true) {
            $next                            = array_shift($this->deliveredOffsets[$partition]);
            $this->commitOffsets[$partition] = $next['offset'] + 1;
        }

        return $this->commitOffsets[$partition];
    }

    public function addFetchOffset(int $partition, int $offset = 1): void
    {
        if (!isset($this->offsets[$partition])) {
            throw new \RuntimeException(sprintf('Partition %s does not exists', $partition));
        }
        $this->offsets[$partition] += $offset;
    }

    public function saveOffsets(int $partition, int $retry = 0): void
    {
        $request = new OffsetCommitRequest();
        $request->setGroupId($this->groupId);
        $request->setGroupInstanceId($this->groupInstanceId);
        $request->setMemberId($this->memberId);
        $request->setGenerationId($this->generationId);
        $topic = (new OffsetCommitRequestTopic())->setName($this->topic);
        $request->setTopics([$topic]);

        $timestamp = (int) (microtime(true) * 1000);
        $offset    = $this->getCommitOffset($partition);
        $topic->setPartitions([
            (new OffsetCommitRequestPartition())->setPartitionIndex($partition)->setCommittedOffset($offset)->setCommitTimestamp($timestamp)->setCommittedMetadata($this->metadatas[$partition] ?? ''),
        ]);

        $broker    = $this->broker;
        $lastError = ErrorCode::UNKNOWN_SERVER_ERROR;
        for ($i = 0; $i <= $retry; $i++) {
            /** @var OffsetCommitResponse $response */
            $response = $broker->getClientByBrokerId($this->coordinatorNodeId)->sendRecv($request);
            $found    = false;
            foreach ($response->getTopics() as $topic) {
                foreach ($topic->getPartitions() as $topicPartition) {
                    if ($topicPartition->getPartitionIndex() !== $partition) {
                        continue;
                    }
                    $found     = true;
                    $errorCode = $topicPartition->getErrorCode();
                    if (ErrorCode::success($errorCode)) {
                        return;
                    }
                    $lastError = $errorCode;
                    // Membership and coordinator changes need Consumer state recovery, not a
                    // blind retry against the same generation and node.
                    if (\in_array($errorCode, [ErrorCode::NOT_COORDINATOR, ErrorCode::COORDINATOR_NOT_AVAILABLE], true) || !ErrorCode::canRetry($errorCode)) {
                        ErrorCode::check($errorCode);
                    }
                }
            }
            if (!$found) {
                throw new \RuntimeException(sprintf('OffsetCommit returned no result for partition %d', $partition));
            }
            if ($i < $retry) {
                KafkaUtil::sleep($this->broker->getConfig()->getGroupRetrySleep());
            }
        }
        // Exhausting transient retries is a failed commit, never a successful silent return.
        ErrorCode::check($lastError);
    }

    public function getGroupId(): string
    {
        return $this->groupId;
    }

    public function getGenerationId(): int
    {
        return $this->generationId;
    }

    /**
     * ListOffsets timestamp. -2 is the start of the log, -1 is the high watermark.
     */
    private function resetTimestamp(): int
    {
        $config = $this->broker->getConfig();
        if ($config instanceof ConsumerConfig && $config->getAutoOffsetReset() === 'latest') {
            return -1;
        }

        return -2;
    }
}
