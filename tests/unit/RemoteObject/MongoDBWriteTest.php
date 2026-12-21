<?php
/**
 * This file is part of Swoole.
 *
 * @link     https://www.swoole.com
 * @contact  team@swoole.com
 * @license  https://github.com/swoole/library/blob/master/LICENSE
 */

declare(strict_types=1);

namespace Swoole\Tests\RemoteObject;

use MongoDB\BSON\Binary;
use MongoDB\BSON\Decimal128;
use MongoDB\BSON\Int64;
use MongoDB\BSON\MaxKey;
use MongoDB\BSON\MinKey;
use MongoDB\BSON\ObjectId;
use MongoDB\BSON\Regex;
use MongoDB\BSON\Timestamp;
use MongoDB\BSON\UTCDateTime;
use MongoDB\Client as MongoClient;
use MongoDB\Driver\WriteConcern;
use MongoDB\Model\BSONArray;
use MongoDB\Model\BSONDocument;
use Swoole\MongoDB\CursorBuffer;
use Swoole\MongoDB\ValueCodec;
use Swoole\RemoteObject;
use Swoole\RemoteObject\Client;
use Swoole\RemoteObject\Context;
use Swoole\RemoteObject\Exception;
use Swoole\Tests\TestCase;

/**
 * @internal
 * @covers \Swoole\MongoDB\RemoteCollection
 * @covers \Swoole\MongoDB\ValueCodec
 * @covers \Swoole\MongoDB\WriteSnapshot
 */
final class MongoDBWriteTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        if (!CursorBuffer::supported()) {
            self::markTestSkipped('Requires ext-mongodb and mongodb/mongodb');
        }
    }

    public function testValueRoundTrip(): void
    {
        $values = [
            'nested' => new BSONDocument(['items' => new BSONArray([
                new ObjectId(), new UTCDateTime(-1234), new Binary("\0a\xff", 128),
                new Decimal128('123456789.12300'), new Regex('^a', 'i'),
                new Timestamp(10, 1234567), new MinKey(), new MaxKey(), new Int64('2147483648'),
            ])]),
            'object'   => (object) ['id' => new ObjectId()],
            'ordinary' => ['bson', ['oid' => 1], 'encodedArgs' => ['document' => 1]],
        ];
        $wire = serialize(ValueCodec::pack($values));
        self::assertSame(serialize($values), serialize(ValueCodec::unpack(Context::decode($wire))));
        $this->expectException(Exception::class);
        Context::decode(serialize($values));
    }

    public function testEncodingDoesNotChangeReferences(): void
    {
        $id      = new ObjectId();
        $args    = [['_id' => &$id]];
        $decoded = ValueCodec::unpack(ValueCodec::pack($args));
        self::assertInstanceOf(ObjectId::class, $id);
        self::assertEquals($id, $decoded[0]['_id']);
    }

    public function testUnknownTagIsRejected(): void
    {
        $this->expectException(Exception::class);
        ValueCodec::unpack([['id' => 'string'], ['id' => 'unknown']]);
    }

    public function testWriteAndReuseBsonValues(): void
    {
        self::coRun(static function (): void {
            swoole_get_default_remote_object_client();
            $dir    = swoole_get_default_remote_object_server_dir();
            $client = new class('unix://' . $dir . '/remote-object-server.sock', 0, ['api_key' => swoole_get_default_remote_object_api_key()]) extends Client {
                public int $calls = 0;

                public function execute(string $path, array $array): array
                {
                    if ($path === '/call_method' || $path === '/to_string') {
                        $this->calls++;
                    }
                    return parent::execute($path, $array);
                }
            };
            $name = 'writes_' . bin2hex(random_bytes(6));
            $col  = $client->create(MongoClient::class, MONGODB_SERVER_URL)->selectCollection('test', $name);
            try {
                $remoteDate    = $client->create(UTCDateTime::class, 42);
                $client->calls = 0;
                $binary        = str_repeat("\0a\xff\n&=+", 1024);
                $insert        = $col->insertOne(document: [
                    'date'   => new UTCDateTime(-1234), 'remote' => $remoteDate,
                    'values' => [new Binary($binary, 128)], 'n' => 0,
                ]);
                self::assertInstanceOf(RemoteObject::class, $insert);
                self::assertTrue($insert->isAcknowledged());
                self::assertSame(1, $insert->getInsertedCount());
                $id = $insert->getInsertedId();
                self::assertInstanceOf(ObjectId::class, $id);
                self::assertSame(24, strlen((string) $id));
                self::assertSame($id, $insert->getInsertedId());
                self::assertSame(1, $client->calls);
                $doc = $col->findOne(filter: ['_id' => $id]);
                self::assertSame('-1234', (string) $doc->date);
                self::assertSame('42', (string) $doc->remote);
                self::assertSame($binary, $doc->values[0]->getData());
                self::assertSame(128, $doc->values[0]->getType());

                $client->calls = 0;
                $update        = $col->updateOne(['_id' => $doc->_id], ['$inc' => ['n' => 1]]);
                self::assertSame(1, $update->getMatchedCount());
                self::assertSame(1, $update->getModifiedCount());
                self::assertSame(0, $update->getUpsertedCount());
                self::assertNull($update->getUpsertedId());
                self::assertSame(1, $client->calls);
                $rows = $col->find(['_id' => ['$in' => [$id]], 'date' => $doc->date, 'values' => $doc->values[0]])->toArray();
                self::assertSame(1, $rows[0]->n);
                $rows[0]->n = 2;
                self::assertSame(1, $col->replaceOne(['_id' => $id], $rows[0])->getModifiedCount());
                self::assertSame(2, $col->findOneAndDelete(['_id' => $rows[0]->_id])->n);

                $client->calls = 0;
                $many          = $col->insertMany([['_id' => 7], ['n' => 5]]);
                self::assertSame(2, $many->getInsertedCount());
                self::assertSame(7, $many->getInsertedIds()[0]);
                self::assertInstanceOf(ObjectId::class, $many->getInsertedIds()[1]);
                self::assertSame(1, $client->calls);
                $upsert = $col->updateOne(['n' => 8], ['$set' => ['v' => 1]], ['upsert' => true]);
                self::assertSame(1, $upsert->getUpsertedCount());
                self::assertInstanceOf(ObjectId::class, $upsert->getUpsertedId());
                $client->calls = 0;
                $deleted       = $col->deleteMany(['_id' => ['$in' => [...$many->getInsertedIds(), $upsert->getUpsertedId()]]]);
                self::assertSame(3, $deleted->getDeletedCount());
                self::assertSame(1, $client->calls);

                $bulk = $col->bulkWrite([['insertOne' => [['n' => 9]]], ['updateOne' => [['n' => 10], ['$set' => ['v' => 1]], ['upsert' => true]]]]);
                self::assertInstanceOf(ObjectId::class, $bulk->getInsertedIds()[0]);
                self::assertInstanceOf(ObjectId::class, $bulk->getUpsertedIds()[1]);
                self::assertSame(1, $bulk->getInsertedCount());
                self::assertSame(1, $bulk->getUpsertedCount());
                self::assertSame(2, $client->calls);

                $text = '1234567890abcdef12345678';
                self::assertSame($text, $col->insertOne(['_id' => $text])->getInsertedId());
                $custom = $col->insertOne(['_id' => ['tenant' => 42]]);
                self::assertSame(42, $custom->getInsertedId()['tenant']);
                self::assertSame(1, $custom->getInsertedCount());

                // Large ID lists are not copied into the write reply. Only the getter falls back.
                $client->calls = 0;
                $large         = $col->insertMany(array_map(static fn (int $i) => ['_id' => $i], range(100, 228)));
                self::assertSame(129, $large->getInsertedCount());
                self::assertSame(1, $client->calls);
                self::assertSame(range(100, 228), $large->getInsertedIds());
                self::assertSame(2, $client->calls);

                $unconfirmed = $col->insertOne(['n' => 11], ['writeConcern' => $client->create(WriteConcern::class, 0)]);
                self::assertFalse($unconfirmed->isAcknowledged());
                self::assertInstanceOf(ObjectId::class, $unconfirmed->getInsertedId());
                try {
                    $unconfirmed->getInsertedCount();
                    self::fail('Expected an unacknowledged write exception');
                } catch (Exception $e) {
                    self::assertSame(\MongoDB\Driver\Exception\LogicException::class, $e->getRemoteClass());
                }
            } finally {
                $col->drop();
            }
        });
    }
}
