<?php
/**
 * This file is part of Swoole.
 *
 * @link     https://www.swoole.com
 * @contact  team@swoole.com
 * @license  https://github.com/swoole/library/blob/master/LICENSE
 */

declare(strict_types=1);

namespace Swoole\Kafka\Consumer\Assignor;

use chdemko\SortedCollection\TreeSet;
use Swoole\Kafka\Consumer\Assignor\Struct\TopicAndPartition;
use Swoole\Kafka\Consumer\Struct\ConsumerGenerationPair;
use Swoole\Kafka\Consumer\Struct\ConsumerGroupMemberMetadata;
use Swoole\Kafka\Consumer\Struct\StickyAssignorUserData;
use Swoole\Kafka\Consumer\Struct\TopicPartition;
use Swoole\Kafka\Group\Struct\ConsumerGroupMemberAssignment;
use Swoole\Kafka\Group\Struct\ConsumerGroupTopic;
use Swoole\Kafka\Protocol\JoinGroup\JoinGroupResponseMember;
use Swoole\Kafka\Protocol\Metadata\MetadataResponseTopic;
use Swoole\Kafka\Protocol\SyncGroup\SyncGroupRequestAssignment;
use Swoole\Kafka\Util\ObjectKeyArray;

class StickyAssignor extends AbstractPartitionAssignor
{
    public const DEFAULT_GENERATION = -1;

    /**
     * @var PartitionMovements
     */
    private $partitionMovements;

    /**
     * Last assignment received by this member, or null before its first completed SyncGroup.
     *
     * @var TopicPartition[]|null
     */
    private $memberAssignment;

    /**
     * @var int|null
     */
    private $memberGeneration;

    /**
     * @param MetadataResponseTopic[] $topicMetadatas
     * @param JoinGroupResponseMember[] $groupMembers
     *
     * @return SyncGroupRequestAssignment[]
     */
    public function assign(array $topicMetadatas, array $groupMembers): array
    {
        $partitions = $memberTopics = $consumerToOwnedPartitions = [];
        if ($this->allSubscriptionsEqual($topicMetadatas, $groupMembers, $partitions, $memberTopics, $consumerToOwnedPartitions)) {
            $assignment = $this->constrainedAssign($partitions, $memberTopics, $consumerToOwnedPartitions);
        } else {
            $assignment = $this->generalAssign($topicMetadatas, $groupMembers, $partitions, $memberTopics);
        }
        /** @var ConsumerGroupMemberAssignment[] $consumerGroupMemberAssignments */
        $consumerGroupMemberAssignments = [];
        /** @var SyncGroupRequestAssignment[] $result */
        $result = [];
        foreach ($assignment as $memberId => $topicPartitionsList) {
            $consumerGroupMemberAssignment = $consumerGroupMemberAssignments[$memberId] = new ConsumerGroupMemberAssignment();

            $topicPartitions = [];
            foreach ($topicPartitionsList as $topicPartitionsItem) {
                $topicPartitions[$topicPartitionsItem->getTopic()][] = $topicPartitionsItem->getPartition();
            }

            $topics = [];
            foreach ($topicPartitions as $topic => $partitions) {
                $topics[$topic] = (new ConsumerGroupTopic())->setTopicName((string) $topic)->setPartitions($partitions);
            }

            $consumerGroupMemberAssignment->setTopics($topics);

            $result[$memberId] = (new SyncGroupRequestAssignment())->setMemberId($memberId);
        }
        foreach ($result as $memberId => $item) {
            $item->setAssignment($consumerGroupMemberAssignments[$memberId]->pack());
        }

        return $result;
    }

    /**
     * @param string[] $topics
     */
    public function subscriptionUserData(array $topics): string
    {
        if ($this->memberAssignment === null) {
            return '';
        }

        return (new StickyAssignorUserData())->setPartitions($this->memberAssignment)->setGeneration($this->memberGeneration)->pack(1);
    }

    public function onAssignment(ConsumerGroupMemberAssignment $assignment, int $generation): void
    {
        $partitions = [];
        foreach ($assignment->getTopics() as $topic) {
            foreach ($topic->getPartitions() as $partition) {
                $partitions[] = new TopicPartition($topic->getTopicName(), $partition);
            }
        }
        $this->memberAssignment = $partitions;
        $this->memberGeneration = $generation;
    }

    /**
     * @param MetadataResponseTopic[] $topicMetadatas
     */
    private function getAllTopics(array $topicMetadatas): array
    {
        $topics = [];
        foreach ($topicMetadatas as $metadata) {
            $topics[] = $metadata->getName();
        }

        return $topics;
    }

    /**
     * Returns true iff all consumers have an identical subscription. Also fills out the passed in consumerToOwnedPartitions with each consumer's previously owned and still-subscribed partitions.
     *
     * @param MetadataResponseTopic[] $topicMetadatas
     * @param JoinGroupResponseMember[] $groupMembers
     */
    private function allSubscriptionsEqual(array $topicMetadatas, array $groupMembers, array &$partitions, array &$memberTopics, array &$consumerToOwnedPartitions): bool
    {
        $allTopics                 = $this->getAllTopics($topicMetadatas);
        $partitions                = [];
        $memberTopics              = [];
        $consumerToOwnedPartitions = [];
        $membersWithOldGeneration  = $membersOfCurrentHighestGeneration = [];
        $maxGeneration             = self::DEFAULT_GENERATION;
        $compareTopics             = null;
        $subscriptionsEqual        = true;
        foreach ($groupMembers as $groupMember) {
            $memberId                    = $groupMember->getMemberId();
            $consumerGroupMemberMetadata = new ConsumerGroupMemberMetadata();
            $consumerGroupMemberMetadata->unpack($groupMember->getMetadata());
            $memberData = new StickyAssignorUserData();
            $data       = $consumerGroupMemberMetadata->getUserData();
            if ($data !== '') {
                $memberData->unpack($data);
            }
            $memberTopics[$memberId] = $topics = $consumerGroupMemberMetadata->getTopics();
            foreach ($topics as $topic) {
                if (!isset($partitions[$topic])) {
                    $partitions[$topic] = $this->getTopicPartitions($topic, $topicMetadatas);
                    sort($partitions[$topic]);
                }
            }

            sort($topics);
            if ($compareTopics === null) {
                $compareTopics = $topics;
            } elseif ($compareTopics !== $topics) {
                // General assignment still needs complete member/topic maps for every member.
                $subscriptionsEqual = false;
            }

            $ownedPartitions = [];
            $generation      = $memberData->getGeneration();

            // Only consider this consumer's owned partitions as valid if it is a member of the current highest generation, or its generation is not present but we have not seen any known generation so far
            if (($generation !== null && $generation >= $maxGeneration) || ($generation === null && $maxGeneration === self::DEFAULT_GENERATION)) {
                // If the current member's generation is higher, all the previously owned partitions are invalid
                if ($generation !== null && $generation > $maxGeneration) {
                    $membersWithOldGeneration          = array_merge($membersWithOldGeneration, $membersOfCurrentHighestGeneration);
                    $membersOfCurrentHighestGeneration = [];
                    $maxGeneration                     = $generation;
                }
                $membersOfCurrentHighestGeneration[] = $memberId;
                foreach ($memberData->getPartitions() as $partition) {
                    if (\in_array($partition->getTopic(), $allTopics)) {
                        $ownedPartitions[] = $partition;
                    }
                }
            }

            $consumerToOwnedPartitions[$memberId] = $ownedPartitions;
        }

        foreach ($membersWithOldGeneration as $consumer) {
            $consumerToOwnedPartitions[$consumer] = [];
        }

        return $subscriptionsEqual;
    }

    /**
     * @return TopicAndPartition[][]
     */
    private function constrainedAssign(array $partitions, array $memberTopics, array $consumerToOwnedPartitions): array
    {
        $unassignedPartitions      = $this->getAllPartitions($partitions);
        $unassignedPartitionsCount = \count($unassignedPartitions);
        $allRevokedPartitions      = [];
        $unfilledMembers           = [];
        $maxCapacityMembers        = [];
        $minCapacityMembers        = [];

        $numberOfConsumers = \count($memberTopics);
        $minQuota          = (int) ($unassignedPartitionsCount / $numberOfConsumers);
        $maxQuota          = (int) ceil($unassignedPartitionsCount / $numberOfConsumers);

        $assignment = [];
        foreach ($memberTopics as $consumer => $_) {
            // Empty members must still receive a SyncGroup entry and be countable below.
            $assignment[$consumer] = [];
        }

        // Reassign as many previously owned partitions as possible
        foreach ($consumerToOwnedPartitions as $consumer => $ownedPartitions) {
            $i = 0;
            /** @var TopicAndPartition[] $ownedPartitions */
            foreach ($ownedPartitions as $tp) {
                if ($i < $maxQuota) {
                    $assignment[$consumer][] = $tp;
                    unset($unassignedPartitions[$tp->getTopic() . '-' . $tp->getPartition()]);
                } else {
                    $allRevokedPartitions[] = $tp;
                }
                $i++;
            }

            if (\count($ownedPartitions) < $minQuota) {
                $unfilledMembers[] = $consumer;
            } else {
                // It's possible for a consumer to be at both min and max capacity if minQuota == maxQuota
                $consumerAssignmentCount = \count($assignment[$consumer]);
                if ($consumerAssignmentCount === $minQuota) {
                    $minCapacityMembers[] = $consumer;
                }
                if ($consumerAssignmentCount === $maxQuota) {
                    $maxCapacityMembers[] = $consumer;
                }
            }
        }

        sort($unfilledMembers);

        // Fill remaining members up to minQuota
        reset($unassignedPartitions);
        while (!empty($unfilledMembers) && !empty($unassignedPartitions)) {
            foreach ($unfilledMembers as $consumerKey => $consumer) {
                /** @var TopicAndPartition $tp */
                $tp                      = current($unassignedPartitions);
                $assignment[$consumer][] = $tp;
                unset($unassignedPartitions[key($unassignedPartitions)]);
                if (\count($assignment[$consumer]) === $minQuota) {
                    $minCapacityMembers[] = $consumer;
                    unset($unfilledMembers[$consumerKey]);
                }
            }
        }

        // If we ran out of unassigned partitions before filling all consumers, we need to start stealing partitions from the over-full consumers at max capacity
        foreach ($unfilledMembers as $consumer) {
            $remainingCapacity = $minQuota - \count($assignment[$consumer]);
            while ($remainingCapacity > 0) {
                $overloadedConsumer = array_shift($maxCapacityMembers);
                if ($overloadedConsumer === null) {
                    throw new \RuntimeException('Some consumers are under capacity but all partitions have been assigned');
                }
                $swappedPartition        = array_shift($assignment[$overloadedConsumer]);
                $assignment[$consumer][] = $swappedPartition;
                $remainingCapacity--;
            }
            $minCapacityMembers[] = $consumer;
        }

        // Otherwise we may have run out of unfilled consumers before assigning all partitions, in which case we should just distribute one partition each to all consumers at min capacity
        foreach ($unassignedPartitions as $unassignedPartition) {
            $underCapacityConsumer = array_shift($minCapacityMembers);
            if ($underCapacityConsumer === null) {
                throw new \RuntimeException('Some partitions are unassigned but all consumers are at maximum capacity');
            }
            // We can skip the bookkeeping of unassignedPartitions and maxCapacityMembers here since we are at the end
            $assignment[$underCapacityConsumer][] = $unassignedPartition;
        }

        return $assignment;
    }

    /**
     * @param MetadataResponseTopic[] $topicMetadatas
     * @param JoinGroupResponseMember[] $groupMembers
     *
     * @return TopicAndPartition[][]
     */
    private function generalAssign(array $topicMetadatas, array $groupMembers, array $partitions, array $memberTopics): array
    {
        $unassignedPartitions = $this->getAllPartitions($partitions);
        /** @var TopicPartition[][] $currentAssignment */
        $currentAssignment        = [];
        $prevAssignment           = new ObjectKeyArray();
        $this->partitionMovements = new PartitionMovements();
        $this->prepopulateCurrentAssignments($groupMembers, $currentAssignment, $prevAssignment);

        // a mapping of all topic partitions to all consumers that can be assigned to them
        $partition2AllPotentialConsumers = new ObjectKeyArray();

        // a mapping of all consumers to all potential topic partitions that can be assigned to them
        $consumer2AllPotentialPartitions = [];

        // initialize partition2AllPotentialConsumers and consumer2AllPotentialPartitions in the following two for loops
        foreach ($topicMetadatas as $entry) {
            $partitionsSize = \count($entry->getPartitions());
            for ($i = 0; $i < $partitionsSize; $i++) {
                $partition2AllPotentialConsumers[new TopicPartition($entry->getName(), $i)] = [];
            }
        }

        foreach ($groupMembers as $groupMember) {
            $consumerId                                   = $groupMember->getMemberId();
            $consumer2AllPotentialPartitions[$consumerId] = [];
            $consumerGroupMemberMetadata                  = new ConsumerGroupMemberMetadata();
            $consumerGroupMemberMetadata->unpack($groupMember->getMetadata());
            $memberData = new StickyAssignorUserData();
            $data       = $consumerGroupMemberMetadata->getUserData();
            if ($data !== '') {
                $memberData->unpack($data);
            }
            foreach ($consumerGroupMemberMetadata->getTopics() as $topic) {
                if (isset($partitions[$topic])) {
                    $size = \count($partitions[$topic]);
                    for ($i = 0; $i < $size; $i++) {
                        $topicPartition                                     = new TopicPartition($topic, $i);
                        $consumer2AllPotentialPartitions[$consumerId][]     = $topicPartition;
                        $partition2AllPotentialConsumers[$topicPartition][] = $consumerId;
                    }
                }
            }
            // add this consumer to currentAssignment (with an empty topic partition assignment) if it does not already exist
            if (!isset($currentAssignment[$consumerId])) {
                $currentAssignment[$consumerId] = [];
            }
        }

        // a mapping of partition to current consumer
        $currentPartitionConsumer = new ObjectKeyArray();
        foreach ($currentAssignment as $key => $entry) {
            foreach ($entry as $topicPartition) {
                $currentPartitionConsumer[$topicPartition] = $key;
            }
        }

        $sortedPartitions = $this->sortPartitions($partition2AllPotentialConsumers);

        // all partitions that need to be assigned (initially set to all partitions but adjusted in the following loop)
        $unassignedPartitions = $sortedPartitions;
        $revocationRequired   = false;
        foreach ($currentAssignment as $key => &$entry) {
            if (isset($consumer2AllPotentialPartitions[$key])) {
                // otherwise (the consumer still exists)
                foreach ($entry as $key2 => $partition) {
                    if (!isset($partition2AllPotentialConsumers[$partition])) {
                        // if this topic partition of this consumer no longer exists remove it from currentAssignment of the consumer
                        unset($entry[$key2], $currentPartitionConsumer[$partition]);
                    } elseif (!\in_array($partition->getTopic(), $memberTopics[$key], true)) {
                        // The consumer no longer subscribes to this partition's topic.
                        unset($entry[$key2], $currentPartitionConsumer[$partition]);
                        $revocationRequired = true;
                    } else {
                        // otherwise, remove the topic partition from those that need to be assigned only if its current consumer is still subscribed to its topic (because it is already assigned and we would want to preserve that assignment as much as possible)
                        unset($unassignedPartitions[(string) $partition]);
                    }
                }
            } else {
                // if a consumer that existed before (and had some partition assignments) is now removed, remove it from currentAssignment
                foreach ($entry as $topicPartition) {
                    unset($currentPartitionConsumer[$topicPartition]);
                }
            }
        }
        unset($entry);
        // at this point we have preserved all valid topic partition to consumer assignments and removed all invalid topic partitions and invalid consumers. Now we need to assign unassignedPartitions to consumers so that the topic partition assignments are as balanced as possible.

        // an ascending sorted set of consumers based on how many topic partitions are already assigned to them
        $sortedCurrentSubscriptions = TreeSet::create(function (string $key1, string $key2) use (&$currentAssignment) {
            $ret = \count($currentAssignment[$key1]) - \count($currentAssignment[$key2]);
            if ($ret === 0) {
                $ret = substr_compare($key1, $key2, 0);
            }

            return $ret;
        })->put(array_keys($currentAssignment));

        $this->balance($currentAssignment, $prevAssignment, $sortedPartitions, $unassignedPartitions, $sortedCurrentSubscriptions,
            $consumer2AllPotentialPartitions, $partition2AllPotentialConsumers, $currentPartitionConsumer, $revocationRequired);

        return $currentAssignment;
    }

    private function balance(array &$currentAssignment, ObjectKeyArray $prevAssignment, array &$sortedPartitions, array &$unassignedPartitions, TreeSet $sortedCurrentSubscriptions,
        array &$consumer2AllPotentialPartitions, ObjectKeyArray $partition2AllPotentialConsumers, ObjectKeyArray $currentPartitionConsumer, bool $revocationRequired): void
    {
        $initializing          = empty($currentAssignment[$sortedCurrentSubscriptions->last()]);
        $reassignmentPerformed = false;

        // assign all unassigned partitions
        foreach ($unassignedPartitions as $partition) {
            /** @var TopicPartition $partition */
            if (empty($partition2AllPotentialConsumers[$partition])) {
                continue;
            }
            $this->assignPartition($partition, $sortedCurrentSubscriptions, $currentAssignment, $consumer2AllPotentialPartitions, $currentPartitionConsumer);
        }

        // narrow down the reassignment scope to only those partitions that can actually be reassigned
        $fixedPartitions = [];
        foreach ($partition2AllPotentialConsumers as $partition => $_) {
            /** @var TopicPartition $partition */
            if (!$this->canParticipateInReassignment2($partition, $partition2AllPotentialConsumers)) {
                $fixedPartitions[] = $partition;
            }
        }
        foreach ($fixedPartitions as $partition1) {
            foreach ($sortedPartitions as $key => $partition2) {
                if ($partition1 === $partition2) {
                    unset($sortedPartitions[$key]);
                }
            }
            foreach ($unassignedPartitions as $key => $partition2) {
                if ($partition1 === $partition2) {
                    unset($unassignedPartitions[$key]);
                }
            }
        }

        // narrow down the reassignment scope to only those consumers that are subject to reassignment
        $fixedAssignments = [];
        foreach ($consumer2AllPotentialPartitions as $consumer => $_) {
            if (!$this->canParticipateInReassignment4($consumer, $currentAssignment, $consumer2AllPotentialPartitions, $partition2AllPotentialConsumers)) {
                unset($sortedCurrentSubscriptions[$consumer]);
                $fixedAssignments[$consumer] = $currentAssignment[$consumer];
                unset($currentAssignment[$consumer]);
            }
        }

        // create a deep copy of the current assignment so we can revert to it if we do not get a more balanced assignment later
        $preBalanceAssignment         = $currentAssignment;
        $preBalancePartitionConsumers = clone $currentPartitionConsumer;

        // if we don't already need to revoke something due to subscription changes, first try to balance by only moving newly added partitions
        if (!$revocationRequired) {
            $this->performReassignments($unassignedPartitions, $currentAssignment, $prevAssignment, $sortedCurrentSubscriptions, $consumer2AllPotentialPartitions, $partition2AllPotentialConsumers, $currentPartitionConsumer);
        }

        $reassignmentPerformed = $this->performReassignments($sortedPartitions, $currentAssignment, $prevAssignment, $sortedCurrentSubscriptions, $consumer2AllPotentialPartitions, $partition2AllPotentialConsumers, $currentPartitionConsumer);

        // if we are not preserving existing assignments and we have made changes to the current assignment make sure we are getting a more balanced assignment; otherwise, revert to previous assignment
        if (!$initializing && $reassignmentPerformed && $this->getBalanceScore($currentAssignment) >= $this->getBalanceScore($preBalanceAssignment)) {
            $currentAssignment        = $preBalanceAssignment;
            $currentPartitionConsumer = new ObjectKeyArray();
            foreach ($preBalancePartitionConsumers as $key => $value) {
                $currentPartitionConsumer[$key] = $value;
            }
        }

        // add the fixed assignments (those that could not change) back
        foreach ($fixedAssignments as $consumer => $entry) {
            $currentAssignment[$consumer] = $entry;
        }
        $sortedCurrentSubscriptions->put(array_keys($fixedAssignments));

        $fixedAssignments = [];
    }

    /**
     * @param JoinGroupResponseMember[] $groupMembers
     * @param TopicPartition[][] $currentAssignment
     */
    private function prepopulateCurrentAssignments(array $groupMembers, array &$currentAssignment, ObjectKeyArray $prevAssignment): void
    {
        // we need to process subscriptions' user data with each consumer's reported generation in mind higher generations overwrite lower generations in case of a conflict note that a conflict could exists only if user data is for different generations

        // for each partition we create a sorted map of its consumers by generation
        $sortedPartitionConsumersByGeneration = new ObjectKeyArray();
        foreach ($groupMembers as $groupMember) {
            $consumer                    = $groupMember->getMemberId();
            $consumerGroupMemberMetadata = new ConsumerGroupMemberMetadata();
            $consumerGroupMemberMetadata->unpack($groupMember->getMetadata());
            $memberData = new StickyAssignorUserData();
            $data       = $consumerGroupMemberMetadata->getUserData();
            if ($data !== '') {
                $memberData->unpack($data);
            }
            $generation = $memberData->getGeneration() ?? self::DEFAULT_GENERATION;
            foreach ($memberData->getPartitions() as $partition) {
                $consumers = isset($sortedPartitionConsumersByGeneration[$partition]) ? $sortedPartitionConsumersByGeneration[$partition] : [];
                if (isset($consumers[$generation])) {
                    // A duplicate owner in one generation must not be assigned twice.
                    trigger_error(sprintf('Partition \'%s\' is assigned to multiple consumers following sticky assignment generation %s.', $partition, $generation), \E_USER_WARNING);
                    continue;
                }
                $consumers[$generation]                           = $consumer;
                $sortedPartitionConsumersByGeneration[$partition] = $consumers;
            }
        }

        // The highest generation owns the current assignment; the next one is retained as the
        // previous owner for sticky reverse movements.
        foreach ($sortedPartitionConsumersByGeneration as $partition => $consumers) {
            if (!$partition instanceof TopicPartition || !\is_array($consumers)) {
                continue;
            }
            krsort($consumers, \SORT_NUMERIC);
            $consumer = reset($consumers);
            if (!\is_string($consumer)) {
                continue;
            }
            $currentAssignment[$consumer][] = $partition;

            $generation = next($consumers);
            if ($generation !== false) {
                $previousGeneration         = key($consumers);
                $prevAssignment[$partition] = new ConsumerGenerationPair($generation, $previousGeneration);
            }
        }
    }

    /**
     * @return TopicAndPartition[]
     */
    private function getAllPartitions(array $partitions): array
    {
        $result = [];
        ksort($partitions);
        foreach ($partitions as $topic => $partitionIndexs) {
            sort($partitionIndexs);
            foreach ($partitionIndexs as $index) {
                $topicName                         = (string) $topic;
                $result[$topicName . '-' . $index] = new TopicAndPartition($topicName, $index);
            }
        }

        return $result;
    }

    private function sortPartitions(ObjectKeyArray $partition2AllPotentialConsumers): array
    {
        /** @var TopicAndPartition[] $keys */
        $keys   = $sortKeys = $partition2AllPotentialConsumers->getKeys();
        $values = $partition2AllPotentialConsumers->getValues();
        uksort($sortKeys, function (string $index1, string $index2) use ($keys, $values) {
            $key1 = $keys[$index1];
            $key2 = $keys[$index2];
            $ret  = \count($values[$index1]) - \count($values[$index2]);
            if ($ret === 0) {
                $ret = substr_compare($key1->getTopic(), $key2->getTopic(), 0);
                if ($ret === 0) {
                    $ret = $key1->getPartition() - $key2->getPartition();
                }
            }

            return $ret;
        });

        return $sortKeys;
    }

    private function assignPartition(TopicPartition $partition, TreeSet $sortedCurrentSubscriptions, array &$currentAssignment, array &$consumer2AllPotentialPartitions, ObjectKeyArray $currentPartitionConsumer): void
    {
        foreach ($sortedCurrentSubscriptions as $consumer) {
            if (\in_array($partition, $consumer2AllPotentialPartitions[$consumer])) {
                unset($sortedCurrentSubscriptions[$consumer]);
                $currentAssignment[$consumer][]       = $partition;
                $currentPartitionConsumer[$partition] = $consumer;
                $sortedCurrentSubscriptions->put([
                    $consumer,
                ]);
                break;
            }
        }
    }

    private function canParticipateInReassignment2(TopicPartition $partition, ObjectKeyArray $partition2AllPotentialConsumers): bool
    {
        // if a partition has two or more potential consumers it is subject to reassignment.
        return \count($partition2AllPotentialConsumers[$partition]) >= 2;
    }

    private function canParticipateInReassignment4(string $consumer, array $currentAssignment, array $consumer2AllPotentialPartitions, ObjectKeyArray $partition2AllPotentialConsumers): bool
    {
        $currentPartitions     = $currentAssignment[$consumer];
        $currentAssignmentSize = \count($currentPartitions);
        $maxAssignmentSize     = \count($consumer2AllPotentialPartitions[$consumer]);
        if ($currentAssignmentSize < $maxAssignmentSize) {
            // if a consumer is not assigned all its potential partitions it is subject to reassignment
            return true;
        }
        foreach ($currentPartitions as $partition) {
            // if any of the partitions assigned to a consumer is subject to reassignment the consumer itself is subject to reassignment
            if ($this->canParticipateInReassignment2($partition, $partition2AllPotentialConsumers)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param TopicPartition[] $reassignablePartitions
     */
    private function performReassignments(array &$reassignablePartitions, array &$currentAssignment, ObjectKeyArray $prevAssignment, TreeSet $sortedCurrentSubscriptions, array &$consumer2AllPotentialPartitions, ObjectKeyArray $partition2AllPotentialConsumers, ObjectKeyArray $currentPartitionConsumer): bool
    {
        $reassignmentPerformed = $modified = false;

        // repeat reassignment until no partition can be moved to improve the balance
        do {
            $modified = false;
            // reassign all reassignable partitions (starting from the partition with least potential consumers and if needed) until the full list is processed or a balance is achieved
            foreach ($reassignablePartitions as $partition) {
                if (!$this->isBalanced($currentAssignment, $sortedCurrentSubscriptions, $consumer2AllPotentialPartitions)) {
                    break;
                }
                $consumer = $currentPartitionConsumer[$partition];

                if (isset($prevAssignment[$partition]) && \count($currentAssignment[$consumer]) > \count($currentAssignment[$prevAssignment[$partition]->getConsumer()]) + 1) {
                    $this->reassignPartition2($partition, $currentAssignment, $sortedCurrentSubscriptions, $currentPartitionConsumer, $prevAssignment[$partition]->getConsumer());
                    $reassignmentPerformed = $modified = true;
                    continue;
                }

                // check if a better-suited consumer exist for the partition; if so, reassign it
                foreach ($partition2AllPotentialConsumers[$partition] as $otherConsumer) {
                    if (\count($currentAssignment[$consumer]) > \count($currentAssignment[$otherConsumer]) + 1) {
                        $this->reassignPartition1($partition, $currentAssignment, $sortedCurrentSubscriptions, $currentPartitionConsumer, $consumer2AllPotentialPartitions);
                        $reassignmentPerformed = $modified = true;
                        break;
                    }
                }
            }
        } while ($modified);

        return $reassignmentPerformed;
    }

    private function getBalanceScore(array $assignment): int
    {
        $score                   = 0;
        $consumer2AssignmentSize = [];
        foreach ($assignment as $key => $entry) {
            $consumer2AssignmentSize[$key] = \count($entry);
        }

        if (reset($consumer2AssignmentSize) !== false) {
            do {
                $consumerAssignmentSize = current($consumer2AssignmentSize);
                foreach ($consumer2AssignmentSize as $otherEntry) {
                    $score += abs($consumerAssignmentSize - $otherEntry);
                }
            } while (next($consumer2AssignmentSize) !== false);
        }

        return $score;
    }

    private function isBalanced(array $currentAssignment, TreeSet $sortedCurrentSubscriptions, array $allSubscriptions): bool
    {
        $min = \count($currentAssignment[$sortedCurrentSubscriptions->first()]);
        $max = \count($currentAssignment[$sortedCurrentSubscriptions->last()]);
        if ($min >= $max - 1) {
            // if minimum and maximum numbers of partitions assigned to consumers differ by at most one return true
            return true;
        }

        // create a mapping from partitions to the consumer assigned to them
        $allPartitions = [];
        foreach ($currentAssignment as $key => $topicPartitions) {
            foreach ($topicPartitions as $topicPartition) {
                $allPartitions[(string) $topicPartition] = $key;
            }
        }

        // for each consumer that does not have all the topic partitions it can get make sure none of the topic partitions it could but did not get cannot be moved to it (because that would break the balance)
        foreach ($sortedCurrentSubscriptions as $consumer) {
            $consumerPartitions     = $currentAssignment[$consumer];
            $consumerPartitionCount = \count($consumerPartitions);

            // skip if this consumer already has all the topic partitions it can get
            if ($consumerPartitionCount == \count($allSubscriptions[$consumer])) {
                continue;
            }

            // otherwise make sure it cannot get any more
            $potentialTopicPartitions = $allSubscriptions[$consumer];
            foreach ($potentialTopicPartitions as $topicPartition) {
                if (!\in_array($topicPartition, $currentAssignment[$consumer])) {
                    $otherConsumer               = $allPartitions[$topicPartition];
                    $otherConsumerPartitionCount = \count($currentAssignment[$otherConsumer]);
                    if ($consumerPartitionCount < $otherConsumerPartitionCount) {
                        return false;
                    }
                }
            }
        }

        return true;
    }

    private function reassignPartition1(TopicPartition $partition, array &$currentAssignment, TreeSet $sortedCurrentSubscriptions, ObjectKeyArray $currentPartitionConsumer, array &$consumer2AllPotentialPartitions): void
    {
        // find the new consumer
        $newConsumer = null;
        foreach ($sortedCurrentSubscriptions as $anotherConsumer) {
            if (\in_array($partition, $consumer2AllPotentialPartitions[$anotherConsumer])) {
                $newConsumer = $anotherConsumer;
                break;
            }
        }

        $this->reassignPartition2($partition, $currentAssignment, $sortedCurrentSubscriptions, $currentPartitionConsumer, $newConsumer);
    }

    private function reassignPartition2(TopicPartition $partition, array &$currentAssignment, TreeSet $sortedCurrentSubscriptions, ObjectKeyArray $currentPartitionConsumer, string $newConsumer): void
    {
        $consumer = $currentPartitionConsumer[$partition];
        // find the correct partition movement considering the stickiness requirement
        $partitionToBeMoved = $this->partitionMovements->getTheActualPartitionToBeMoved($partition, $consumer, $newConsumer);
        $this->processPartitionMovement($partitionToBeMoved, $newConsumer, $currentAssignment, $sortedCurrentSubscriptions, $currentPartitionConsumer);
    }

    private function processPartitionMovement(TopicPartition $partition, string $newConsumer, array &$currentAssignment, TreeSet $sortedCurrentSubscriptions, ObjectKeyArray $currentPartitionConsumer): void
    {
        $oldConsumer = $currentPartitionConsumer[$partition];

        unset($sortedCurrentSubscriptions[$oldConsumer], $sortedCurrentSubscriptions[$newConsumer]);

        $this->partitionMovements->movePartition($partition, $oldConsumer, $newConsumer);

        $index = array_search($partition, $currentAssignment[$oldConsumer]);
        if ($index !== false) {
            unset($currentAssignment[$oldConsumer][$index]);
        }
        $currentAssignment[$newConsumer][] = $partition;

        $currentPartitionConsumer[$partition] = $newConsumer;

        $sortedCurrentSubscriptions->put([
            $newConsumer,
            $oldConsumer,
        ]);
    }
}
