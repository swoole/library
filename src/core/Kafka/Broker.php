<?php
/**
 * This file is part of Swoole.
 *
 * @link     https://www.swoole.com
 * @contact  team@swoole.com
 * @license  https://github.com/swoole/library/blob/master/LICENSE
 */

declare(strict_types=1);

namespace Swoole\Kafka;

use Swoole\Kafka\Client\ClientInterface;
use Swoole\Kafka\Consumer\ConsumerConfig;
use Swoole\Kafka\Exception\NoAliveBrokerException;
use Swoole\Kafka\Producer\ProducerConfig;
use Swoole\Kafka\Protocol\ErrorCode;
use Swoole\Kafka\Protocol\Metadata\MetadataRequest;
use Swoole\Kafka\Protocol\Metadata\MetadataRequestTopic;
use Swoole\Kafka\Protocol\Metadata\MetadataResponse;
use Swoole\Kafka\Protocol\Metadata\MetadataResponseTopic;
use Swoole\Kafka\Util\KafkaUtil;

class Broker
{
    /**
     * @var ProducerConfig|ConsumerConfig
     */
    protected $config;

    /**
     * @var string[]
     */
    protected $brokers;

    /**
     * @var ClientInterface[]
     */
    protected $clients = [];

    /**
     * @var MetadataResponseTopic[]
     */
    protected $topicsMeta = [];

    /**
     * @var string[]
     */
    protected $metaUpdatedTopics = [];

    /**
     * @param ProducerConfig|ConsumerConfig $config
     */
    public function __construct($config)
    {
        $this->config = $config;
    }

    public function close(): void
    {
        foreach ($this->clients as $client) {
            $client->close();
        }
        $this->clients = [];
    }

    public function updateBrokers(): void
    {
        $config = $this->config;
        $seeds  = $config instanceof ConsumerConfig ? $config->getBroker() : $config->getBrokers();
        if ($seeds === null || $seeds === [] || $seeds === '') {
            $seeds = $config->getBootstrapServers();
        }
        $seeds = \is_string($seeds) ? explode(',', $seeds) : $seeds;
        $seeds = array_values(array_filter($seeds, static fn ($seed): bool => \is_string($seed) && trim($seed) !== ''));
        if ($seeds === []) {
            throw new \InvalidArgumentException('At least one broker or bootstrapServer is required');
        }

        $clientClass = KafkaUtil::getClientClass($config->getClient());
        $socketClass = KafkaUtil::getSocketClass($config->getSocket());
        $response    = null;
        $lastError   = null;
        foreach (self::shuffleValues($seeds) as $seed) {
            $url = self::parseAddress($seed);
            /** @var ClientInterface $client */
            $client = new $clientClass($url['host'], $url['port'], $config, $socketClass);
            try {
                $client->connect();
                $response = $this->updateMetadata([], $client);
                break;
            } catch (\Throwable $e) {
                // One unreachable seed must not fail discovery when several are configured; try the next one.
                if (!KafkaUtil::isTransportError($e)) {
                    throw $e;
                }
                Trace::log(sprintf('broker discovery seed %s failed: %s', $seed, $e->getMessage()));
                $lastError = $e;
            } finally {
                $client->close();
            }
        }
        if ($response === null) {
            throw $lastError ?? new NoAliveBrokerException('No brokers are available');
        }

        $brokers = [];
        foreach ($response->getBrokers() as $broker) {
            $host = $broker->getHost();
            // Store brackets around IPv6 literals; parseAddress() removes them for Swoole.
            $brokers[$broker->getNodeId()] = (str_contains($host, ':') ? "[{$host}]" : $host) . ':' . $broker->getPort();
        }
        if ($brokers === []) {
            throw new NoAliveBrokerException('No brokers are available');
        }

        $this->setBrokers($brokers);
    }

    public function updateMetadata(array $topics = [], ?ClientInterface $client = null): MetadataResponse
    {
        if ($client === null) {
            $client = $this->getClient();
        }
        $config    = $this->config;
        $pending   = $topics;
        $required  = $topics !== [];
        $response  = new MetadataResponse();
        $lastError = ErrorCode::LEADER_NOT_AVAILABLE;
        for ($attempt = 0; $attempt < 30; $attempt++) {
            $request     = new MetadataRequest();
            $topicsArray = [];
            foreach ($pending as $topic) {
                $topicsArray[] = (new MetadataRequestTopic())->setName($topic);
            }
            $request->setTopics($topicsArray !== [] ? $topicsArray : null);
            $request->setAllowAutoTopicCreation($config->getAutoCreateTopic());
            /** @var MetadataResponse $response */
            $response    = $client->sendRecv($request);
            $topicsMeta  = [];
            $retryTopics = [];
            $ready       = [];
            foreach ($response->getTopics() as $topicItem) {
                $errorCode = $topicItem->getErrorCode();
                if (ErrorCode::success($errorCode)) {
                    $topicsMeta[] = $topicItem;
                    $ready[]      = $topicItem->getName();
                    continue;
                }
                switch ($errorCode) {
                    case ErrorCode::UNKNOWN_TOPIC_OR_PARTITION:
                        // Creating is off, so this will not start existing on a later attempt.
                        if (!$config->getAutoCreateTopic()) {
                            ErrorCode::check($errorCode);
                        }
                        $retryTopics[] = $topicItem->getName();
                        $lastError     = $errorCode;
                        break;
                    case ErrorCode::LEADER_NOT_AVAILABLE:
                    case ErrorCode::NOT_LEADER_OR_FOLLOWER:
                        $retryTopics[] = $topicItem->getName();
                        $lastError     = $errorCode;
                        break;
                    default:
                        ErrorCode::check($errorCode);
                }
            }
            // Replace a topic already stored. Appending every refresh kept a copy of each response and grew without bound.
            $byName = [];
            foreach (array_merge($this->topicsMeta, $topicsMeta) as $topicMeta) {
                $byName[$topicMeta->getName()] = $topicMeta;
            }
            $this->topicsMeta = array_values($byName);
            if ($ready !== []) {
                $this->metaUpdatedTopics = array_values(array_unique(array_merge($this->metaUpdatedTopics, $ready)));
            }
            if ($retryTopics === []) {
                return $response;
            }
            // A lookup of every topic is how brokers are discovered. One topic still electing a leader
            // must not fail that. A caller that named its topics does need those topics to be ready.
            if ($attempt === 29) {
                if ($required) {
                    ErrorCode::check($lastError);
                }

                return $response;
            }
            $pending = $retryTopics;
            KafkaUtil::sleep(0.1);
        }

        return $response;
    }

    public function getClient(?int $brokerId = null): ClientInterface
    {
        if ($brokerId !== null) {
            return $this->getClientByBrokerId($brokerId);
        }
        // When no broker id is given (metadata, FindCoordinator, ...), try brokers in random
        // order until one connects. A single random pick lets one down broker veto the request.
        $lastError = null;
        foreach (self::shuffleValues(array_keys($this->brokers)) as $candidate) {
            try {
                return $this->getClientByBrokerId($candidate);
            } catch (\Throwable $e) {
                if (!KafkaUtil::isTransportError($e)) {
                    throw $e;
                }
                $lastError = $e;
            }
        }
        throw $lastError ?? new NoAliveBrokerException('No brokers are available');
    }

    public function getClientByBrokerId(int $brokerId): ClientInterface
    {
        if (!isset($this->brokers[$brokerId]) && \count($this->brokers) === 1) {
            // A single manually configured endpoint is the fallback regardless of the broker's
            // node id. Multiple endpoints require explicit nodeId => address keys.
            $this->brokers[$brokerId] = array_values($this->brokers)[0];
        }
        if (!isset($this->brokers[$brokerId])) {
            throw new \InvalidArgumentException(sprintf('Not found brokerId %d; configure nodeId => address or enable broker discovery', $brokerId));
        }

        $url = self::parseAddress($this->brokers[$brokerId]);
        if (isset($this->clients[$brokerId])) {
            $client = $this->clients[$brokerId];
            if (!$client->getSocket()->isConnected()) {
                $client = $this->setClientConnection($brokerId);
            }
        } else {
            $client = $this->setClientConnection($brokerId);
        }

        return $client;
    }

    /**
     * @return string|string[]
     */
    public function getBrokers()
    {
        return $this->brokers;
    }

    /**
     * @param string|string[] $brokers
     */
    public function setBrokers($brokers): self
    {
        if (\is_string($brokers)) {
            $this->brokers = explode(',', $brokers);
        } elseif (\is_array($brokers)) {
            $this->brokers = $brokers;
        } else {
            throw new \InvalidArgumentException(sprintf('The type of brokers must be string or array, and the current type is %s', \gettype($brokers)));
        }
        if ($this->brokers === [] || $this->brokers === ['']) {
            throw new \InvalidArgumentException('The broker list must not be empty');
        }

        return $this;
    }

    /**
     * @return ProducerConfig|ConsumerConfig
     */
    public function getConfig()
    {
        return $this->config;
    }

    /**
     * @param string|string[]|null $topics
     *
     * @return MetadataResponseTopic[]
     */
    public function getTopicsMeta($topics = null): array
    {
        if ($topics) {
            $notFoundTopics = [];
            foreach ((array) $topics as $topic) {
                if (!\in_array($topic, $this->metaUpdatedTopics)) {
                    $notFoundTopics[] = $topic;
                }
            }
            if ($notFoundTopics) {
                $this->updateMetadata($notFoundTopics);
            }
        }

        return $this->topicsMeta;
    }

    /**
     * Drop both the readiness marker and the cached response, so the next lookup really refreshes.
     *
     * @param string[] $topics
     */
    public function invalidateTopics(array $topics): void
    {
        if ($topics === []) {
            return;
        }
        $this->metaUpdatedTopics = array_values(array_diff($this->metaUpdatedTopics, $topics));
        $this->topicsMeta        = array_values(array_filter($this->topicsMeta, static function (MetadataResponseTopic $topicMeta) use ($topics): bool {
            return !\in_array($topicMeta->getName(), $topics, true);
        }));
    }

    public function getBrokerIdByTopic(string $topic, int $partition): ?int
    {
        $lastError      = ErrorCode::LEADER_NOT_AVAILABLE;
        $foundPartition = false;
        for ($attempt = 0; $attempt < 2; $attempt++) {
            if (!\in_array($topic, $this->metaUpdatedTopics)) {
                $this->updateMetadata([$topic]);
            }
            foreach ($this->topicsMeta as $topicMeta) {
                if ($topicMeta->getName() !== $topic) {
                    continue;
                }
                foreach ($topicMeta->getPartitions() as $topicPartition) {
                    if ($topicPartition->getPartitionIndex() !== $partition) {
                        continue;
                    }
                    $foundPartition = true;
                    $errorCode      = $topicPartition->getErrorCode();
                    if (ErrorCode::success($errorCode) && $topicPartition->getLeaderId() >= 0) {
                        return $topicPartition->getLeaderId();
                    }
                    // An absent partition remains null for the caller's InvalidArgumentException;
                    // an unelected/erroring leader instead forces one real metadata refresh.
                    $lastError = ErrorCode::success($errorCode) ? ErrorCode::LEADER_NOT_AVAILABLE : $errorCode;
                    break 2;
                }
            }
            if (!$foundPartition) {
                return null;
            }
            if ($attempt === 0) {
                $this->invalidateTopics([$topic]);
            }
        }

        ErrorCode::check($lastError);

        return null;
    }

    /**
     * @template T
     *
     * @param array<T> $values
     *
     * @return array<T>
     */
    private static function shuffleValues(array $values): array
    {
        $values = array_values($values);
        shuffle($values);

        return $values;
    }

    /**
     * Set the Kafka Client Connection.
     */
    /**
     * @return array{host: string, port: int}
     */
    private static function parseAddress(string $address): array
    {
        $address = trim($address);
        if (preg_match('/^\[([0-9A-Fa-f:.]+)](?::(\d+))?$/', $address, $matches) === 1) {
            $host = $matches[1];
            $port = isset($matches[2]) ? (int) $matches[2] : 9092;
        } else {
            if (substr_count($address, ':') > 1) {
                throw new \InvalidArgumentException(sprintf('IPv6 broker addresses must be bracketed: %s', $address));
            }
            [$host, $port] = array_pad(explode(':', $address, 2), 2, 9092);
            $port          = (int) $port;
        }
        if ($host === '' || $port < 1 || $port > 65535) {
            throw new \InvalidArgumentException(sprintf('Invalid broker address %s', $address));
        }

        return ['host' => $host, 'port' => $port];
    }

    private function setClientConnection(?int $brokerId): ClientInterface
    {
        $url         = self::parseAddress($this->brokers[$brokerId]);
        $clientClass = KafkaUtil::getClientClass($this->config->getClient());
        /** @var ClientInterface $client */
        $client = new $clientClass($url['host'], $url['port'], $this->config, KafkaUtil::getSocketClass($this->config->getSocket()));
        $client->connect();
        $this->clients[$brokerId] = $client;

        return $client;
    }
}
