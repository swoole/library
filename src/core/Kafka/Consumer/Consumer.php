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

use Swoole\Coroutine\Channel;
use Swoole\Kafka\Broker;
use Swoole\Kafka\Consumer\Assignor\PartitionAssignorInterface;
use Swoole\Kafka\Consumer\Assignor\StickyAssignor;
use Swoole\Kafka\Consumer\Struct\ConsumerGroupMemberMetadata;
use Swoole\Kafka\Exception\KafkaErrorException;
use Swoole\Kafka\Group\CoordinatorType;
use Swoole\Kafka\Group\GroupManager;
use Swoole\Kafka\Group\ProtocolType;
use Swoole\Kafka\Group\Struct\ConsumerGroupMemberAssignment;
use Swoole\Kafka\Group\Struct\ConsumerGroupTopic;
use Swoole\Kafka\Protocol\ErrorCode;
use Swoole\Kafka\Protocol\Fetch\FetchableTopic;
use Swoole\Kafka\Protocol\Fetch\FetchPartition;
use Swoole\Kafka\Protocol\Fetch\FetchRequest;
use Swoole\Kafka\Protocol\Fetch\FetchResponse;
use Swoole\Kafka\Protocol\FindCoordinator\FindCoordinatorResponse;
use Swoole\Kafka\Protocol\JoinGroup\JoinGroupRequestProtocol;
use Swoole\Kafka\Timer\TimerInterface;
use Swoole\Kafka\Trace;
use Swoole\Kafka\Util\KafkaUtil;

class Consumer
{
    /**
     * @var ConsumerConfig
     */
    protected $config;

    /**
     * @var PartitionAssignorInterface|null
     */
    protected $partitionAssignor;

    /**
     * @var Broker
     */
    protected $broker;

    /**
     * @var callable|null
     */
    protected $consumeCallback;

    /**
     * @var GroupManager
     */
    protected $groupManager;

    /**
     * @var OffsetManager[]
     */
    protected $offsetManagers = [];

    /**
     * @var string
     */
    protected $memberId = '';

    /**
     * @var int
     */
    protected $generationId;

    /**
     * @var array
     */
    protected $fetchOptions = [];

    /**
     * @var int
     */
    protected $emptyMessageCountInLoop = 0;

    /**
     * @var TimerInterface
     */
    protected $timer;

    private bool $fetchRouteIncomplete = false;

    /**
     * @var bool
     */
    private $manualAssignment = false;

    /**
     * @var int
     */
    private $rejoinAttempts = 0;

    /**
     * @var bool
     */
    private $rejoining = false;

    /**
     * @var bool
     */
    private $rejoinRequired = false;

    /**
     * @var bool
     */
    private $resetMemberId = false;

    /**
     * @var bool
     */
    private $closing = false;

    /**
     * @var int
     */
    private $assignmentEpoch = 0;

    /**
     * @var Channel[]
     */
    private $rejoinWaiters = [];

    /**
     * @var bool
     */
    private $started = false;

    /**
     * @var ConsumeMessage[]
     */
    private $messages = [];

    /**
     * @var float
     */
    private $lastHeartbeatTime = 0;

    /**
     * @var int|null
     */
    private $heartbeatTimerId;

    /**
     * @var ConsumerGroupMemberAssignment
     */
    private $consumerGroupMemberAssignment;

    /**
     * @var FindCoordinatorResponse
     */
    private $coordinator;

    public function __construct(ConsumerConfig $config, ?callable $consumeCallback = null)
    {
        $this->config          = $config;
        $this->consumeCallback = $consumeCallback;

        $timerClass  = KafkaUtil::getTimerClass($config->getTimer());
        $this->timer = new $timerClass();

        // Topic names are filled in by resolveTopicPattern() when only a pattern was configured.
        Trace::log('consumer construct');
        $this->broker = $broker = new Broker($config);
        if ($config->getUpdateBrokers()) {
            Trace::log('consumer update brokers');
            $broker->updateBrokers();
        } else {
            $broker->setBrokers($config->getBroker());
        }

        if ($config->getTopicPattern() !== '') {
            Trace::log('consumer topic pattern ' . $config->getTopicPattern());
            $this->resolveTopicPattern();
            Trace::log('consumer topics ' . implode(',', $config->getTopic()));
        }

        if ($config->getAssignedPartitions() !== []) {
            $this->manualAssignment = true;
            Trace::log('consumer assign configured');
            $this->assignConfiguredPartitions();
            Trace::log('consumer construct done assigned');

            return;
        }

        $this->groupManager = $groupManager = new GroupManager($broker);
        $groupId            = $config->getGroupId();

        Trace::log('consumer metadata ' . implode(',', $config->getTopic()));
        $this->broker->updateMetadata($config->getTopic());

        // findCoordinator
        Trace::log('consumer coordinator ' . $groupId);
        $this->coordinator = $groupManager->findCoordinator($groupId, CoordinatorType::GROUP, $config->getGroupRetry(), $config->getGroupRetrySleep());

        Trace::log('consumer rejoin ' . $groupId);
        $this->rejoin();
        Trace::log('consumer construct done ' . $groupId);
    }

    public function __destruct()
    {
        // Destruction only releases local resources. A network LeaveGroup can block shutdown;
        // explicit close() remains responsible for leaving the group cleanly.
        try {
            $this->stopHeartbeat();
            $this->broker->close();
        } catch (\Throwable) {
        }
    }

    public function rejoin(): void
    {
        if ($this->rejoining) {
            // Only one coroutine owns JoinGroup/SyncGroup. Waiting here always yields, so the
            // start() loop cannot starve the coroutine performing the rejoin.
            $channel               = new Channel(1);
            $this->rejoinWaiters[] = $channel;
            $failure               = $channel->pop(-1);
            if ($failure instanceof \Throwable) {
                throw $failure;
            }

            return;
        }

        $this->rejoining      = true;
        $this->rejoinRequired = true;
        $this->messages       = [];
        $this->assignmentEpoch++;
        $this->stopHeartbeat();
        try {
            $this->performRejoin();
            $this->rejoinRequired = false;
            $failure              = null;
        } catch (\Throwable $e) {
            $failure = $e;
        } finally {
            $this->rejoining = false;
            if (!$this->closing && !$this->manualAssignment && $this->heartbeatTimerId === null) {
                $this->startHeartbeat();
            }
            $waiters             = $this->rejoinWaiters;
            $this->rejoinWaiters = [];
            foreach ($waiters as $waiter) {
                if (!$waiter->isFull()) {
                    $waiter->push($failure);
                }
            }
        }
        if ($failure !== null) {
            throw $failure;
        }
    }

    public function close(): void
    {
        Trace::log('consumer close member=' . $this->memberId);
        $this->closing  = true;
        $this->started  = false;
        $this->messages = [];
        $this->assignmentEpoch++;
        // Stop timer callbacks first, and always release every broker connection even when the
        // coordinator is unreachable during LeaveGroup.
        $this->stopHeartbeat();
        try {
            if (!$this->manualAssignment && $this->memberId !== '') {
                $config  = $this->config;
                $groupId = $config->getGroupId();
                $this->groupManager->leaveGroup($groupId, $this->memberId, $config->getGroupInstanceId(), $config->getGroupRetry(), $config->getGroupRetrySleep());
            }
        } finally {
            $this->broker->close();
        }
        Trace::log('consumer close done');
    }

    public function start(): void
    {
        $consumeCallback = $this->consumeCallback;
        if ($consumeCallback === null) {
            throw new \InvalidArgumentException('consumeCallback must not null');
        }
        $interval      = $this->config->getInterval();
        $this->started = true;
        $autoCommit    = $this->config->getAutoCommit();
        while ($this->started) {
            $inCallback = false;
            try {
                $message = $this->consume();
                if ($message === null) {
                    if ($interval > 0 && $this->emptyMessageCountInLoop === \count($this->fetchOptions)) {
                        KafkaUtil::sleep($interval);
                    } else {
                        // Even interval=0 must yield when a fetch was skipped or returned no I/O.
                        KafkaUtil::sleep(0.001);
                    }
                } else {
                    $inCallback = true;
                    $consumeCallback($message);
                    $inCallback = false;
                    if ($autoCommit) {
                        $this->ack($message);
                    }
                }
            } catch (\Throwable $e) {
                // A callback may itself call Kafka. Its failure belongs to the application.
                if ($inCallback || !KafkaUtil::isTransportError($e)) {
                    throw $e;
                }
                // A long-running start() loop survives a network outage. Fatal protocol errors,
                // callback bugs and offset-state errors still propagate to the application.
                Trace::log(sprintf('consume retry after %s: %s', $e::class, $e->getMessage()));
                try {
                    $callback = $this->config->getExceptionCallback();
                    if ($callback) {
                        $callback($e);
                    }
                } catch (\Throwable $callbackError) {
                    Trace::log(sprintf('consume exception callback failed %s: %s', $callbackError::class, $callbackError->getMessage()));
                }
                KafkaUtil::sleep($this->config->getGroupRetrySleep());
            }
        }
    }

    public function stop(): void
    {
        $this->started = false;
    }

    public function consume(): ?ConsumeMessage
    {
        if ($this->messages === []) {
            $this->fetchMessages();
        }
        $message = array_shift($this->messages);
        if ($message !== null) {
            $offset = $message->getOffset();
            if ($offset === null) {
                throw new \RuntimeException('A consumed record is missing its absolute offset');
            }
            $this->getOffsetManager($message->getTopic())->trackConsumedOffset($message->getPartition(), $offset);
        }

        return $message;
    }

    public function ack(ConsumeMessage $message): void
    {
        if ($message->getConsumer() !== $this) {
            throw new \InvalidArgumentException('Cannot acknowledge a message issued by another consumer');
        }
        $offset = $message->getOffset();
        if ($offset === null) {
            throw new \InvalidArgumentException('Cannot acknowledge a message without its absolute offset');
        }

        $topic         = $message->getTopic();
        $offsetManager = $this->getOffsetManager($topic);
        $partition     = $message->getPartition();
        $offsetManager->ackOffset($partition, $offset);
        if ($this->config->getGroupId() === '') {
            // Manual assignment without a group has no coordinator: ack advances local progress only.
            return;
        }

        $commitOffset = $offsetManager->getCommitOffset($partition);
        for ($attempt = 0; $attempt <= $this->config->getGroupRetry(); $attempt++) {
            try {
                $offsetManager->saveOffsets($partition, $this->config->getOffsetRetry());
                $offsetManager->advanceFetchOffset($partition, $commitOffset);

                return;
            } catch (KafkaErrorException $e) {
                $code = $e->getCode();
                if ($attempt >= $this->config->getGroupRetry()) {
                    throw $e;
                }
                if (\in_array($code, [ErrorCode::UNKNOWN_MEMBER_ID, ErrorCode::ILLEGAL_GENERATION, ErrorCode::REBALANCE_IN_PROGRESS], true)) {
                    $this->rejoin();
                    $offsetManager = $this->getOffsetManager($topic);
                    $offsetManager->restoreCommitOffset($partition, $commitOffset);
                } elseif (\in_array($code, [ErrorCode::NOT_COORDINATOR, ErrorCode::COORDINATOR_NOT_AVAILABLE], true)) {
                    $this->refreshCoordinator();
                } else {
                    throw $e;
                }
                KafkaUtil::sleep($this->config->getGroupRetrySleep());
            } catch (\Throwable $e) {
                // Commits also need the coordinator connection; rediscover it and retry.
                if (!KafkaUtil::isTransportError($e)) {
                    throw $e;
                }
                if ($attempt >= $this->config->getGroupRetry()) {
                    throw $e;
                }
                $this->refreshCoordinator();
                KafkaUtil::sleep($this->config->getGroupRetrySleep());
            }
        }
    }

    public function getConfig(): ConsumerConfig
    {
        return $this->config;
    }

    public function getBroker(): Broker
    {
        return $this->broker;
    }

    public function getOffsetManager(string $topic): OffsetManager
    {
        if (!isset($this->offsetManagers[$topic])) {
            throw new \RuntimeException(sprintf('Topic %s does not exists', $topic));
        }

        return $this->offsetManagers[$topic];
    }

    protected function initFetchOptions(): void
    {
        $fetchOptions = [];
        $incomplete   = false;
        $topics       = $this->config->getTopic();
        $metadata     = [];
        foreach ($this->broker->getTopicsMeta($topics) as $topicMeta) {
            $metadata[$topicMeta->getName()] = $topicMeta;
        }
        foreach ($topics as $topic) {
            $assigned = $this->getFetchPartitions($topic);
            if ($assigned === []) {
                continue;
            }
            $partitions = [];
            if (isset($metadata[$topic])) {
                foreach ($metadata[$topic]->getPartitions() as $partition) {
                    $partitions[$partition->getPartitionIndex()] = $partition;
                }
            }
            foreach ($assigned as $index) {
                $partition = $partitions[$index] ?? null;
                if ($partition === null) {
                    $incomplete = true;
                    continue;
                }
                $error = $partition->getErrorCode();
                if (!ErrorCode::canRetry($error)) {
                    ErrorCode::check($error);
                }
                if (!ErrorCode::success($error) || $partition->getLeaderId() < 0) {
                    // Keep polling healthy leaders while this partition is being elected.
                    $incomplete = true;
                    continue;
                }
                $fetchOptions[$partition->getLeaderId()][$topic][] = $index;
            }
        }
        $this->fetchOptions         = $fetchOptions;
        $this->fetchRouteIncomplete = $incomplete;
    }

    protected function fetchMessages(int $attempt = 0): void
    {
        // A fetch during rejoin uses a member the coordinator has not accepted yet.
        // A manually assigned consumer has no group generation and does not heartbeat.
        if (!$this->manualAssignment) {
            if ($this->rejoining || $this->rejoinRequired) {
                $this->rejoin();

                return;
            }
            if ($this->heartbeatTimerId === null) {
                Trace::log('fetch skipped heartbeat stopped');
                KafkaUtil::sleep(0.001);

                return;
            }
            $this->checkBeartbeat();
        }
        Trace::log('fetch begin');

        $config  = $this->config;
        $request = new FetchRequest();
        $request->setReplicaId($config->getReplicaId());
        $request->setMinBytes($config->getMinBytes());
        $request->setMaxBytes($config->getMaxBytes());
        $request->setMaxWait($config->getMaxWait());
        $request->setRackId($config->getRackId());
        $topics      = [];
        $currentList = current($this->fetchOptions);
        if ($currentList === false) {
            if ($this->fetchRouteIncomplete) {
                $this->refreshFetchRoutes();
            }
            $currentList                   = reset($this->fetchOptions);
            $this->emptyMessageCountInLoop = 0;
        }
        $nodeId = key($this->fetchOptions);
        next($this->fetchOptions);
        if (empty($this->fetchOptions)) {
            // avoid dead cycle.
            Trace::log('fetch sleep empty options');
            KafkaUtil::sleep(1);
        }
        if (!$currentList) {
            return;
        }
        $requestedOffsets = [];
        foreach ($currentList as $topic => $partitions) {
            $topic           = (string) $topic;
            $fetchPartitions = [];
            foreach ($partitions as $partition) {
                $requestedOffsets[$topic][$partition] = $this->getOffsetManager($topic)->getFetchOffset($partition);
                $fetchPartitions[]                    = (new FetchPartition())->setPartitionIndex($partition)->setFetchOffset($requestedOffsets[$topic][$partition])->setMaxBytes($config->getMaxBytes());
            }
            $topics[] = (new FetchableTopic())->setName($topic)->setFetchPartitions($fetchPartitions);
        }
        $request->setTopics($topics);

        $assignmentEpoch = $this->assignmentEpoch;
        try {
            /** @var FetchResponse $response */
            $response = $this->broker->getClient($nodeId)->sendRecv($request);
        } catch (\Throwable $e) {
            // A transport failure means the cached leader route may be stale; refresh it and let start() retry with backoff.
            $this->recoverFetchRoute($e);
            throw $e;
        }
        if ($assignmentEpoch !== $this->assignmentEpoch) {
            return;
        }
        $errorCode = $response->getErrorCode();
        if ($errorCode === ErrorCode::REBALANCE_IN_PROGRESS && !$this->manualAssignment) {
            $this->rejoin();

            return;
        }
        if (ErrorCode::canRetry($errorCode)) {
            $this->retryFetch($attempt, $errorCode);

            return;
        }
        ErrorCode::check($errorCode);

        $messages     = [];
        $nextOffsets  = [];
        $madeProgress = false;
        $truncated    = false;
        foreach ($response->getTopics() as $topic) {
            $topicName            = $topic->getName();
            $offsetManager        = $this->getOffsetManager($topicName);
            $needUpdatePartitions = [];
            foreach ($topic->getPartitions() as $partition) {
                $partitionIndex = $partition->getPartitionIndex();
                $errorCode      = $partition->getErrorCode();
                switch ($errorCode) {
                    case ErrorCode::OFFSET_OUT_OF_RANGE:
                        $needUpdatePartitions[] = $partitionIndex;
                        break;
                    case ErrorCode::UNKNOWN_MEMBER_ID:
                    case ErrorCode::ILLEGAL_GENERATION:
                    case ErrorCode::REBALANCE_IN_PROGRESS:
                        if ($this->manualAssignment) {
                            ErrorCode::check($errorCode);
                        }
                        $this->rejoin();

                        return;
                    default:
                        if (ErrorCode::canRetry($errorCode)) {
                            $this->retryFetch($attempt, $errorCode);

                            return;
                        }
                        ErrorCode::check($errorCode);
                        $recordBatch = $partition->getRecords();
                        $requested   = $requestedOffsets[$topicName][$partitionIndex] ?? $offsetManager->getFetchOffset($partitionIndex);
                        $nextOffset  = $recordBatch->getNextOffset();
                        if ($nextOffset !== null) {
                            $nextOffsets[] = [$offsetManager, $partitionIndex, $nextOffset];
                            $madeProgress  = $madeProgress || $nextOffset > $requested;
                        }
                        $truncated = $truncated || $recordBatch->isTruncated();
                        foreach ($recordBatch->getRecords() as $record) {
                            $recordOffset = $record->getOffset();
                            if ($recordOffset === null) {
                                throw new \RuntimeException('A fetched record is missing its absolute offset');
                            }
                            // Brokers return the whole batch when the requested offset falls in
                            // its middle. Deliver only records at or after the request snapshot.
                            if ($recordOffset < $requested) {
                                continue;
                            }
                            $messages[] = new ConsumeMessage($this, $topicName, $partitionIndex, $record->getKey(), $record->getValue(), $record->getHeaders(), $recordOffset);
                        }
                }
            }
            if ($needUpdatePartitions) {
                try {
                    $offsetManager->updateListOffsets($needUpdatePartitions, $config->getOffsetRetry());
                } catch (\Throwable $e) {
                    // ListOffsets is leader-routed too; refresh the route on transport failures.
                    $this->recoverFetchRoute($e);
                    throw $e;
                }
            }
        }
        if (!$madeProgress && $truncated && $messages === []) {
            throw new \RuntimeException('Fetch made no progress because every batch was truncated; increase maxBytes or maxFrameLength');
        }
        if ($assignmentEpoch !== $this->assignmentEpoch) {
            return;
        }
        // A later partition may abort the whole response. Publish its offsets only
        // when the corresponding messages can be delivered.
        foreach ($nextOffsets as [$manager, $partition, $nextOffset]) {
            $manager->advanceFetchOffset($partition, $nextOffset);
        }
        $this->messages = $messages;
        if (empty($messages)) {
            $this->emptyMessageCountInLoop++;
        }
    }

    protected function startHeartbeat(): void
    {
        $this->lastHeartbeatTime = microtime(true);
        $self                    = \WeakReference::create($this);
        $this->heartbeatTimerId  = $this->timer->tick((int) ($this->config->getGroupHeartbeat() * 1000), static function () use ($self) {
            $consumer = $self->get();
            if (!$consumer instanceof self) {
                return;
            }
            try {
                $consumer->heartbeat();
            } catch (\Throwable $e) {
                // An uncaught timer exception is process-fatal. Keep the timer alive so a later
                // tick can retry, and report through the configured callback when available.
                Trace::log(sprintf('heartbeat failed %s: %s', $e::class, $e->getMessage()));
                try {
                    $callback = $consumer->getConfig()->getExceptionCallback();
                    if ($callback) {
                        $callback($e);
                    }
                } catch (\Throwable $callbackError) {
                    Trace::log(sprintf('heartbeat exception callback failed %s: %s', $callbackError::class, $callbackError->getMessage()));
                }
            }
        });
    }

    protected function stopHeartbeat(): void
    {
        if ($this->heartbeatTimerId) {
            $this->timer->clear($this->heartbeatTimerId);
            $this->heartbeatTimerId = null;
        }
    }

    protected function heartbeat(): void
    {
        $config = $this->config;
        for ($attempt = 0;; $attempt++) {
            try {
                $this->groupManager->heartbeat($config->getGroupId(), $config->getGroupInstanceId(), $this->memberId, $this->generationId);

                return;
            } catch (KafkaErrorException $kafkaErrorException) {
                switch ($kafkaErrorException->getCode()) {
                    case ErrorCode::REBALANCE_IN_PROGRESS:
                    case ErrorCode::UNKNOWN_MEMBER_ID:
                    case ErrorCode::ILLEGAL_GENERATION:
                        $this->rejoin();

                        return;
                    case ErrorCode::NOT_COORDINATOR:
                    case ErrorCode::COORDINATOR_NOT_AVAILABLE:
                        $this->refreshCoordinator();

                        return;
                    default:
                        throw $kafkaErrorException;
                }
            } catch (\Throwable $e) {
                // A broker going down yields a connection error, not NOT_COORDINATOR.
                // Rediscover the coordinator and retry once against the new address.
                if ($attempt > 0 || !KafkaUtil::isTransportError($e)) {
                    throw $e;
                }
                $this->refreshCoordinator();
            }
        }
    }

    protected function checkBeartbeat(): void
    {
        $time = microtime(true);
        if ($time - $this->lastHeartbeatTime >= $this->config->getGroupHeartbeat()) {
            $this->lastHeartbeatTime = $time;
            $this->heartbeat();
        }
    }

    /**
     * @return int[]
     */
    protected function getFetchPartitions(string $topic): array
    {
        $partitions = [];
        foreach ($this->consumerGroupMemberAssignment->getTopics() as $consumerGroupMemberAssignmentTopic) {
            if ($consumerGroupMemberAssignmentTopic->getTopicName() === $topic) {
                foreach ($consumerGroupMemberAssignmentTopic->getPartitions() as $partition) {
                    $partitions[] = $partition;
                }
                break;
            }
        }

        return $partitions;
    }

    private function performRejoin(): void
    {
        rejoinBegin:
        try {
            Trace::log(sprintf('rejoin begin member=%s', $this->memberId));
            $config       = $this->config;
            $groupManager = $this->groupManager;
            $groupId      = $config->getGroupId();
            $topics       = $config->getTopic();

            $metadata = new ConsumerGroupMemberMetadata();
            $metadata->setTopics($config->getTopic());
            $assignor = $this->getPartitionAssignor();
            $metadata->setUserData($assignor->subscriptionUserData($config->getTopic()));
            $metadataContent = $metadata->pack();
            $protocolName    = 'group';
            $protocols       = [
                (new JoinGroupRequestProtocol())->setName($protocolName)->setMetadata($metadataContent),
            ];

            // UNKNOWN_MEMBER_ID requires a fresh registration; otherwise preserve the member id
            // (and the static instance id) across generation and rebalance changes.
            $memberId            = $this->resetMemberId ? '' : ($this->memberId !== '' ? $this->memberId : $config->getMemberId());
            $response            = $groupManager->joinGroup($groupId, $memberId, ProtocolType::CONSUMER, $config->getGroupInstanceId(), $protocols, (int) ($config->getSessionTimeout() * 1000), (int) ($config->getRebalanceTimeout() * 1000), $config->getGroupRetry(), $config->getGroupRetrySleep());
            $this->memberId      = $response->getMemberId();
            $this->generationId  = $response->getGenerationId();
            $this->resetMemberId = false;

            if ($this->groupManager->isLeader()) {
                $assignments = $assignor->assign($this->broker->getTopicsMeta(), $this->groupManager->getJoinGroupResponse()->getMembers());
                $response    = $groupManager->syncGroup($groupId, $config->getGroupInstanceId(), $this->memberId, $this->generationId, $protocolName, ProtocolType::CONSUMER, $assignments, $config->getGroupRetry(), $config->getGroupRetrySleep());
            } else {
                $response = $groupManager->syncGroup($groupId, $config->getGroupInstanceId(), $this->memberId, $this->generationId, $protocolName, ProtocolType::CONSUMER, [], $config->getGroupRetry(), $config->getGroupRetrySleep());
            }

            $this->consumerGroupMemberAssignment = $consumerGroupMemberAssignment = new ConsumerGroupMemberAssignment();
            $data                                = $response->getAssignment();
            if ($data !== '') {
                $consumerGroupMemberAssignment->unpack($data);
            }
            if ($assignor instanceof StickyAssignor) {
                $assignor->onAssignment($consumerGroupMemberAssignment, $this->generationId);
            }

            $this->initFetchOptions();
            $this->offsetManagers = [];
            foreach ($topics as $topic) {
                $topic = (string) $topic;
                // OffsetCommit ownership follows this member's SyncGroup assignment, not every
                // partition present in cluster metadata.
                $this->offsetManagers[$topic] = $offsetManager = new OffsetManager($this->broker, $this->coordinator->getNodeId(), $topic, $this->getFetchPartitions($topic), $groupId, $config->getGroupInstanceId(), $this->memberId, $this->generationId);
                $offsetManager->updateOffsets($config->getOffsetRetry());
            }

            $this->rejoinAttempts = 0;
            Trace::log(sprintf('rejoin done member=%s generation=%d', $this->memberId, $this->generationId));
        } catch (KafkaErrorException $ke) {
            switch ($ke->getCode()) {
                case ErrorCode::UNKNOWN_MEMBER_ID:
                    $this->memberId      = '';
                    $this->generationId  = -1;
                    $this->resetMemberId = true;
                    // Fall through to the bounded membership retry.
                    // no break
                case ErrorCode::ILLEGAL_GENERATION:
                case ErrorCode::REBALANCE_IN_PROGRESS:
                case ErrorCode::NOT_COORDINATOR:
                case ErrorCode::COORDINATOR_NOT_AVAILABLE:
                    if (++$this->rejoinAttempts > $this->config->getGroupRetry()) {
                        throw $ke;
                    }
                    if (\in_array($ke->getCode(), [ErrorCode::NOT_COORDINATOR, ErrorCode::COORDINATOR_NOT_AVAILABLE], true)) {
                        $this->refreshCoordinator();
                    }
                    Trace::log(sprintf('rejoin retry code=%d attempt=%d', $ke->getCode(), $this->rejoinAttempts));
                    KafkaUtil::sleep($this->config->getGroupRetrySleep());
                    goto rejoinBegin;
                default:
                    // FENCED_INSTANCE_ID means another static instance owns this identity.
                    throw $ke;
            }
        } catch (\Throwable $e) {
            // JoinGroup/SyncGroup/OffsetFetch all depend on the coordinator connection.
            // Rediscover it and retry the whole rejoin a bounded number of times.
            if (!KafkaUtil::isTransportError($e)) {
                throw $e;
            }
            if (++$this->rejoinAttempts > $this->config->getGroupRetry()) {
                throw $e;
            }
            $this->refreshCoordinator();
            Trace::log(sprintf('rejoin transport retry attempt=%d', $this->rejoinAttempts));
            KafkaUtil::sleep($this->config->getGroupRetrySleep());
            goto rejoinBegin;
        }
    }

    private function refreshCoordinator(): void
    {
        $config            = $this->config;
        $this->coordinator = $this->groupManager->findCoordinator($config->getGroupId(), CoordinatorType::GROUP, $config->getGroupRetry(), $config->getGroupRetrySleep());
        foreach ($this->offsetManagers as $offsetManager) {
            $offsetManager->setCoordinatorNodeId($this->coordinator->getNodeId());
        }
    }

    /**
     * Invalidate and rebuild the cached leader route after a transport failure.
     *
     * Non-transport errors are passed back to the caller, which rethrows them. If the refresh
     * itself fails, only trace it: the original connection error must not be masked, and the
     * next Fetch triggers the refresh again.
     */
    private function recoverFetchRoute(\Throwable $e): void
    {
        if (!KafkaUtil::isTransportError($e)) {
            return;
        }
        try {
            $this->refreshFetchRoutes();
        } catch (\Throwable $refreshError) {
            Trace::log(sprintf('fetch route refresh failed %s: %s', $refreshError::class, $refreshError->getMessage()));
        }
    }

    private function refreshFetchRoutes(): void
    {
        // If metadata lookup fails, try again on the next poll.
        $this->fetchRouteIncomplete = true;
        $this->broker->invalidateTopics($this->config->getTopic());
        $this->initFetchOptions();
    }

    private function retryFetch(int $attempt, int $errorCode): void
    {
        if ($attempt >= $this->config->getGroupRetry()) {
            ErrorCode::check($errorCode);
        }
        $this->refreshFetchRoutes();
        KafkaUtil::sleep($this->config->getGroupRetrySleep());
        $this->fetchMessages($attempt + 1);
    }

    private function getPartitionAssignor(): PartitionAssignorInterface
    {
        if (!$this->partitionAssignor instanceof PartitionAssignorInterface) {
            $assignorClass           = $this->config->getPartitionAssignmentStrategy();
            $this->partitionAssignor = new $assignorClass();
        }

        return $this->partitionAssignor;
    }

    private function resolveTopicPattern(): void
    {
        $pattern = $this->config->getTopicPattern();
        set_error_handler(static function (): bool {
            return true;
        });
        try {
            $valid = preg_match($pattern, '') !== false;
        } finally {
            restore_error_handler();
        }
        if (!$valid) {
            throw new \InvalidArgumentException(sprintf('Invalid topic pattern "%s"', $pattern));
        }

        $this->broker->updateMetadata();
        $topics = [];
        foreach ($this->broker->getTopicsMeta() as $topicMeta) {
            if (preg_match($pattern, $topicMeta->getName()) === 1) {
                $topics[] = $topicMeta->getName();
            }
        }
        if ($topics === []) {
            throw new \InvalidArgumentException(sprintf('No topic matches "%s"', $pattern));
        }
        $this->config->setTopic($topics);
    }

    private function assignConfiguredPartitions(): void
    {
        $config   = $this->config;
        $topics   = [];
        $byTopic  = [];
        foreach ($config->getAssignedPartitions() as $topic => $partitions) {
            $topic      = (string) $topic;
            $topics[]   = $topic;
            $indexes    = [];
            foreach ($partitions as $partition) {
                $indexes[] = (int) $partition;
            }
            $byTopic[$topic] = $indexes;
        }
        $config->setTopic($topics);
        $this->broker->updateMetadata($topics);

        $groupTopics = [];
        foreach ($byTopic as $topic => $indexes) {
            $topic         = (string) $topic;
            $groupTopics[] = (new ConsumerGroupTopic())->setTopicName($topic)->setPartitions($indexes);
        }
        $assignment = new ConsumerGroupMemberAssignment();
        $assignment->setTopics($groupTopics);
        $this->consumerGroupMemberAssignment = $assignment;
        $this->initFetchOptions();

        $groupId = $config->getGroupId();
        $nodeId  = -1;
        if ($groupId !== '') {
            $this->groupManager = new GroupManager($this->broker);
            $this->coordinator  = $this->groupManager->findCoordinator($groupId, CoordinatorType::GROUP, $config->getGroupRetry(), $config->getGroupRetrySleep());
            $nodeId             = $this->coordinator->getNodeId();
        }
        foreach ($byTopic as $topic => $indexes) {
            $topic                        = (string) $topic;
            $this->offsetManagers[$topic] = $offsetManager = new OffsetManager($this->broker, $nodeId, $topic, $indexes, $groupId, null, '', -1);
            if ($groupId !== '') {
                $offsetManager->updateOffsets($config->getOffsetRetry());
            } else {
                $offsetManager->updateListOffsets($indexes, $config->getOffsetRetry());
            }
        }
    }
}
