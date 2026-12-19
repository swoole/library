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

use Swoole\Kafka\Consumer\Assignor\PartitionMovements;
use Swoole\Kafka\Consumer\Assignor\StickyAssignor;
use Swoole\Kafka\Consumer\Struct\ConsumerGroupMemberMetadata;
use Swoole\Kafka\Consumer\Struct\ConsumerPair;
use Swoole\Kafka\Consumer\Struct\StickyAssignorUserData;
use Swoole\Kafka\Consumer\Struct\TopicPartition;
use Swoole\Kafka\Group\Struct\ConsumerGroupMemberAssignment;
use Swoole\Kafka\Group\Struct\ConsumerGroupTopic;
use Swoole\Kafka\Protocol\JoinGroup\JoinGroupResponseMember;
use Swoole\Kafka\Protocol\Metadata\MetadataResponsePartition;
use Swoole\Kafka\Protocol\Metadata\MetadataResponseTopic;
use Swoole\Tests\TestCase;

/**
 * @internal
 * @covers \Swoole\Kafka\Consumer\Assignor\PartitionMovements
 * @covers \Swoole\Kafka\Consumer\Assignor\StickyAssignor
 * @covers \Swoole\Kafka\Consumer\Struct\StickyAssignorUserData
 */
class StickyAssignorTest extends TestCase
{
    public function testV1UserDataMatchesKafkaBytes(): void
    {
        $data = (new StickyAssignorUserData())->setGeneration(7)->setPartitions([new TopicPartition('t', 0)]);
        $hex  = '00000001000174000000010000000000000007';
        $this->assertSame($hex, bin2hex($data->pack(1)));

        $decoded = new StickyAssignorUserData();
        $decoded->unpack(hex2bin($hex));
        $this->assertSame(7, $decoded->getGeneration());
        $this->assertSame('t', $decoded->getPartitions()[0]->getTopic());
        $this->assertSame(0, $decoded->getPartitions()[0]->getPartition());
    }

    public function testV0UserDataOmitsGenerationAndDecodesSafely(): void
    {
        $data = (new StickyAssignorUserData())->setGeneration(7)->setPartitions([new TopicPartition('t', 0)]);
        $hex  = '000000010001740000000100000000';
        $this->assertSame($hex, bin2hex($data->pack(0)));

        $decoded = new StickyAssignorUserData();
        $decoded->unpack(hex2bin($hex));
        $this->assertNull($decoded->getGeneration());
        $this->assertCount(1, $decoded->getPartitions());
    }

    public function testMalformedUserDataIsRejectedWithoutHugeAllocation(): void
    {
        $this->expectException(\RuntimeException::class);
        (new StickyAssignorUserData())->unpack(hex2bin('0000ffff'));
    }

    public function testEveryMemberReportsItsPreviousAssignment(): void
    {
        $assignor = new StickyAssignor();
        $this->assertSame('', $assignor->subscriptionUserData(['t']));

        $assignment = (new ConsumerGroupMemberAssignment())->setTopics([
            (new ConsumerGroupTopic())->setTopicName('t')->setPartitions([0, 1]),
        ]);
        $assignor->onAssignment($assignment, 7);
        $decoded = new StickyAssignorUserData();
        $decoded->unpack($assignor->subscriptionUserData(['t']));

        $this->assertSame(7, $decoded->getGeneration());
        $this->assertSame([0, 1], array_map(static fn (TopicPartition $p): int => $p->getPartition(), $decoded->getPartitions()));
    }

    public function testEmptyMembersAreIncludedInAssignment(): void
    {
        $result = (new StickyAssignor())->assign([$this->topic('t', 1)], [$this->member('A', ['t']), $this->member('B', ['t'])]);

        $this->assertSame(['A', 'B'], array_keys($result));
        $assignments = array_map(fn ($item): array => $this->decode($item->getAssignment()), $result);
        $this->assertCount(1, $assignments['A'] + $assignments['B']);
        $this->assertCount(0, $assignments['B']);
    }

    public function testUnequalSubscriptionsAssignOnlyEligibleTopics(): void
    {
        $result = (new StickyAssignor())->assign(
            [$this->topic('a', 2), $this->topic('b', 1)],
            [$this->member('A', ['a']), $this->member('B', ['b'])]
        );
        $assignments = array_map(fn ($item): array => $this->decode($item->getAssignment()), $result);

        $this->assertSame(['a' => [0, 1]], $assignments['A']);
        $this->assertSame(['b' => [0]], $assignments['B']);
    }

    public function testNewestGenerationWinsConflictingOwnership(): void
    {
        $old    = (new StickyAssignorUserData())->setGeneration(1)->setPartitions([new TopicPartition('t', 0)])->pack(1);
        $new    = (new StickyAssignorUserData())->setGeneration(2)->setPartitions([new TopicPartition('t', 0)])->pack(1);
        $result = (new StickyAssignor())->assign([$this->topic('t', 1)], [
            $this->member('A', ['t'], $old),
            $this->member('B', ['t'], $new),
        ]);
        $assignments = array_map(fn ($item): array => $this->decode($item->getAssignment()), $result);

        $this->assertSame([], $assignments['A']);
        $this->assertSame(['t' => [0]], $assignments['B']);
    }

    public function testScaleOutRetainsUniqueBalancedAssignments(): void
    {
        $result = (new StickyAssignor())->assign([$this->topic('t', 5)], [
            $this->previousOwner('A', [0, 1, 2]),
            $this->previousOwner('B', [3, 4]),
            $this->member('C', ['t']),
            $this->member('D', ['t']),
        ]);
        $assigned = array_map(fn ($item): array => $this->decode($item->getAssignment())['t'], $result);
        $this->assertCount(4, $assigned);
        $this->assertEqualsCanonicalizing([1, 1, 1, 2], array_values(array_map('count', $assigned)));
        $this->assertEqualsCanonicalizing([0, 1, 2, 3, 4], array_merge(...array_values($assigned)));
        $this->assertSame(3, \count(array_intersect([0, 1, 2], $assigned['A'])) + \count(array_intersect([3, 4], $assigned['B'])));
    }

    public function testSameGenerationCannotAssignAPartitionTwice(): void
    {
        $result = (new StickyAssignor())->assign([$this->topic('t', 1)], [
            $this->previousOwner('A', [0]),
            $this->previousOwner('B', [0]),
        ]);
        $this->assertCount(2, $result);
        $partitions = [];
        foreach ($result as $item) {
            $partitions = array_merge($partitions, $this->decode($item->getAssignment())['t'] ?? []);
        }
        $this->assertSame([0], $partitions);
    }

    public function testPartitionMovementRecordsPersistAndCanBeRemoved(): void
    {
        $movements = new PartitionMovements();
        $partition = new TopicPartition('t', 0);
        $pair      = new ConsumerPair('A', 'B');
        $movements->addPartitionMovementRecord($partition, $pair);

        $this->assertSame($partition, $movements->getTheActualPartitionToBeMoved($partition, 'B', 'A'));
        $this->assertSame($pair, $movements->removeMovementRecordOfPartition($partition));
        $this->assertTrue($movements->isSticky());
    }

    private function previousOwner(string $id, array $indexes): JoinGroupResponseMember
    {
        $partitions = array_map(static fn (int $index): TopicPartition => new TopicPartition('t', $index), $indexes);
        $data       = (new StickyAssignorUserData())->setGeneration(1)->setPartitions($partitions)->pack(1);

        return $this->member($id, ['t'], $data);
    }

    private function member(string $id, array $topics, string $userData = ''): JoinGroupResponseMember
    {
        $metadata = (new ConsumerGroupMemberMetadata())->setTopics($topics)->setUserData($userData);

        return (new JoinGroupResponseMember())->setMemberId($id)->setMetadata($metadata->pack());
    }

    private function topic(string $name, int $count): MetadataResponseTopic
    {
        $partitions = [];
        for ($i = 0; $i < $count; $i++) {
            $partitions[] = (new MetadataResponsePartition())->setPartitionIndex($i)->setLeaderId(1);
        }

        return (new MetadataResponseTopic())->setName($name)->setPartitions($partitions);
    }

    private function decode(string $data): array
    {
        $assignment = new ConsumerGroupMemberAssignment();
        $assignment->unpack($data);
        $result = [];
        foreach ($assignment->getTopics() as $topic) {
            $result[$topic->getTopicName()] = $topic->getPartitions();
        }

        return $result;
    }
}
