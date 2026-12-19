<?php
/**
 * This file is part of Swoole.
 *
 * @link     https://www.swoole.com
 * @contact  team@swoole.com
 * @license  https://github.com/swoole/library/blob/master/LICENSE
 */

declare(strict_types=1);

namespace Swoole\Kafka\Producer;

use Swoole\Kafka\Broker;
use Swoole\Kafka\Exception\ConnectionException;
use Swoole\Kafka\Exception\ProduceException;
use Swoole\Kafka\Exception\SocketException;
use Swoole\Kafka\Producer\Partitioner\PartitionerInterface;
use Swoole\Kafka\Protocol\ErrorCode;
use Swoole\Kafka\Protocol\Produce\PartitionProduceData;
use Swoole\Kafka\Protocol\Produce\ProduceRequest;
use Swoole\Kafka\Protocol\Produce\ProduceResponse;
use Swoole\Kafka\Protocol\Produce\TopicProduceData;
use Swoole\Kafka\Protocol\RecordBatch\Record;
use Swoole\Kafka\Protocol\RecordBatch\RecordBatch;
use Swoole\Kafka\Protocol\RecordBatch\RecordHeader;
use Swoole\Kafka\Trace;
use Swoole\Kafka\Util\KafkaUtil;

class Producer
{
    /**
     * @var ProducerConfig
     */
    protected $config;

    /**
     * @var Broker
     */
    protected $broker;

    /**
     * @var PartitionerInterface
     */
    protected $partitioner;

    public function __construct(ProducerConfig $config)
    {
        $this->config = $config;
        $this->broker = $broker = new Broker($config);
        if ($config->getUpdateBrokers()) {
            $broker->updateBrokers();
        } else {
            $broker->setBrokers($config->getBrokers());
        }
        $class             = $config->getPartitioner();
        $this->partitioner = new $class();
    }

    /**
     * @param RecordHeader[]|array $headers
     */
    public function send(string $topic, ?string $value, ?string $key = null, array $headers = [], ?int $partitionIndex = null): void
    {
        $message  = new ProduceMessage($topic, $value, $key, $headers, $partitionIndex);
        $messages = [$message];
        $this->sendBatch($messages);
    }

    /**
     * @param ProduceMessage[] $messages
     */
    public function sendBatch(array $messages): void
    {
        Trace::log('produce begin count=' . \count($messages));
        $config      = $this->config;
        $broker      = $this->broker;
        $acks        = $config->getAcks();
        $recvTimeout = $config->getRecvTimeout();
        $timeoutMs   = $recvTimeout < 0 ? 60000 : (int) ($recvTimeout * 1000);

        $timestamp = (int) (microtime(true) * 1000);
        $topics    = [];
        foreach ($messages as $message) {
            $topics[] = $message->getTopic();
        }
        $topicsMeta = $broker->getTopicsMeta($topics);

        /** @var PartitionProduceData[][] $pending */
        $pending = [];
        foreach ($messages as $message) {
            $topicName      = $message->getTopic();
            $value          = $message->getValue();
            $key            = $message->getKey();
            $partitionIndex = $message->getPartitionIndex() ?? $this->partitioner->partition($topicName, $value, $key, $topicsMeta);
            if (isset($pending[$topicName][$partitionIndex])) {
                $partition   = $pending[$topicName][$partitionIndex];
                $recordBatch = $partition->getRecords();
                $records     = $recordBatch->getRecords();
            } else {
                $partition = $pending[$topicName][$partitionIndex] = (new PartitionProduceData())->setPartitionIndex($partitionIndex)->setRecords($recordBatch = new RecordBatch());
                $recordBatch->setProducerId($config->getProducerId());
                $recordBatch->setProducerEpoch($config->getProducerEpoch());
                $recordBatch->setPartitionLeaderEpoch($config->getPartitionLeaderEpoch());
                $recordBatch->setFirstTimestamp($timestamp);
                $recordBatch->setMaxTimestamp($timestamp);
                $recordBatch->setLastOffsetDelta(-1);
                $records = [];
            }
            $offsetDelta = $recordBatch->getLastOffsetDelta() + 1;
            $recordBatch->setLastOffsetDelta($offsetDelta);
            $record  = $records[] = (new Record())->setKey($key)->setValue($value);
            $headers = [];
            foreach ($message->getHeaders() as $headerKey => $headerValue) {
                $headers[] = $headerValue instanceof RecordHeader ? $headerValue : (new RecordHeader())->setHeaderKey((string) $headerKey)->setValue($headerValue);
            }
            $record->setHeaders($headers);
            $record->setOffsetDelta($offsetDelta);
            $record->setTimestampDelta(((int) (microtime(true) * 1000)) - $timestamp);
            $recordBatch->setRecords($records);
        }

        for ($attempt = 0; $attempt <= $config->getProduceRetry() && $pending !== []; $attempt++) {
            $requests = [];
            foreach ($pending as $topicName => $partitions) {
                $topicName = (string) $topicName;
                foreach ($partitions as $partition) {
                    $brokerId = $broker->getBrokerIdByTopic($topicName, $partition->getPartitionIndex());
                    if ($brokerId === null) {
                        throw new \InvalidArgumentException(sprintf('Topic %s does not have partition %d', $topicName, $partition->getPartitionIndex()));
                    }
                    $requests[$brokerId][$topicName][] = $partition;
                }
            }

            $lastError = ErrorCode::UNKNOWN_SERVER_ERROR;
            foreach ($requests as $brokerId => $topics) {
                $topicData = [];
                foreach ($topics as $topicName => $partitions) {
                    // PHP converts a numeric string map key back to int; protocol setters require
                    // the original topic name to be restored as a string.
                    $topicData[] = (new TopicProduceData())->setName((string) $topicName)->setPartitions($partitions);
                }
                $request  = (new ProduceRequest())->setAcks($acks)->setTimeoutMs($timeoutMs)->setTopics($topicData);
                $response = $this->sendProduceRequest($brokerId, $request, $acks !== 0);
                if ($response === null) {
                    // acks=0 skips the response, but the other brokers still need their batches.
                    continue;
                }
                foreach ($response->getResponses() as $responseTopic) {
                    $topicName = $responseTopic->getName();
                    foreach ($responseTopic->getPartitions() as $partition) {
                        $partitionIndex = $partition->getPartitionIndex();
                        $errorCode      = $partition->getErrorCode();
                        if (ErrorCode::success($errorCode)) {
                            unset($pending[$topicName][$partitionIndex]);
                            if ($pending[$topicName] === []) {
                                unset($pending[$topicName]);
                            }
                            continue;
                        }
                        $lastError = $errorCode;
                        // Response retries are at-least-once: REQUEST_TIMED_OUT and similar errors
                        // can be ambiguous without full idempotent-producer sequence state.
                        if (!ErrorCode::canRetry($errorCode)) {
                            ErrorCode::check($errorCode);
                        }
                    }
                }
            }

            if ($acks === 0) {
                break;
            }
            if ($pending !== [] && $attempt < $config->getProduceRetry()) {
                $broker->invalidateTopics(array_map('strval', array_keys($pending)));
                Trace::log(sprintf('produce retry attempt=%d', $attempt));
                KafkaUtil::sleep($config->getProduceRetrySleep());
            } elseif ($pending !== []) {
                ErrorCode::check($lastError);
            }
        }
        Trace::log('produce end');
    }

    public function close(): void
    {
        Trace::log('producer close');
        $this->broker->close();
        Trace::log('producer close done');
    }

    public function getConfig(): ProducerConfig
    {
        return $this->config;
    }

    public function getBroker(): Broker
    {
        return $this->broker;
    }

    private function sendProduceRequest(int $brokerId, ProduceRequest $request, bool $hasResponse): ?ProduceResponse
    {
        $client = null;
        try {
            $client        = $this->broker->getClient($brokerId);
            $correlationId = $client->send($request, null, $hasResponse);
            if (!$hasResponse) {
                return null;
            }
            $result = $client->recv($correlationId);
            if (!$result instanceof ProduceResponse) {
                throw new \RuntimeException('Unexpected Produce response type');
            }

            return $result;
        } catch (ConnectionException|SocketException|\RuntimeException $e) {
            try {
                $client?->close();
            } catch (\Throwable) {
            }
            // A transport failure leaves leadership unconfirmed. Invalidate cached metadata so
            // the next application send resolves the leader again. This batch is still not replayed.
            $topics = [];
            foreach ($request->getTopics() as $topicData) {
                $topics[] = $topicData->getName();
            }
            $this->broker->invalidateTopics($topics);
            throw new ProduceException('Produce outcome is unknown; the broker may have appended the batch, so it was not replayed automatically', 0, $e);
        }
    }
}
