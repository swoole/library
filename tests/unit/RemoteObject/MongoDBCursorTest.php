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

use MongoDB\BSON\ObjectId;
use MongoDB\BSON\UTCDateTime;
use MongoDB\Client as MongoClient;
use MongoDB\Model\BSONArray;
use MongoDB\Model\BSONDocument;
use MongoDB\Operation\Find;
use MongoDB\Operation\FindOneAndUpdate;
use Swoole\Coroutine;
use Swoole\Coroutine\Channel;
use Swoole\MongoDB\CursorBatch;
use Swoole\MongoDB\CursorBuffer;
use Swoole\MongoDB\RemoteCollection;
use Swoole\RemoteObject;
use Swoole\RemoteObject\Client;
use Swoole\RemoteObject\Exception;
use Swoole\Tests\TestCase;

/**
 * @internal
 * @covers \Swoole\MongoDB\CursorBatch
 * @covers \Swoole\MongoDB\CursorBuffer
 * @covers \Swoole\MongoDB\RemoteCollection
 * @covers \Swoole\RemoteObject\Adapter
 */
final class MongoDBCursorTest extends TestCase
{
    public function testFiniteCursorSelection(): void
    {
        if (!CursorBuffer::supported()) {
            self::markTestSkipped('Requires ext-mongodb and mongodb/mongodb');
        }
        $collection = (new MongoClient(MONGODB_SERVER_URL))->test->cursor;
        $prepare    = static fn (string $method, array $args, bool $accept = true) => RemoteCollection::prepare($collection, $method, $args, $accept);
        self::assertSame(CursorBatch::TYPE_MAP, $prepare('find', [], false));
        self::assertSame(CursorBatch::TYPE_MAP, $prepare('aggregate', [[['$match' => ['i' => 1]]]]));
        self::assertNull($prepare('aggregate', [[['$changeStream' => []]]]));
        self::assertNull($prepare('find', [[], ['cursorType' => Find::TAILABLE_AWAIT]]));
        self::assertNull($prepare('find', ['options' => ['cursorType' => Find::TAILABLE]]));
        self::assertNull($prepare('findOne', [], false));
        self::assertNull($prepare('findOne', [[], ['codec' => new \stdClass()]]));
        $map = ['root' => 'array', 'document' => 'object'];
        self::assertSame($map, $prepare('find', [[], ['typeMap' => $map]]));
        self::assertNull($prepare('find', [[], ['typeMap' => $map]], false));
        foreach ([['root' => BSONDocument::class], ['fieldPaths' => ['data' => 'array']], ['root' => 'bson']] as $custom) {
            self::assertNull($prepare('find', [[], ['typeMap' => $custom]]));
            self::assertNull($prepare('findOneAndDelete', ['options' => ['typeMap' => $custom]]));
        }
    }

    public function testCancelledReadIsNotReplayed(): void
    {
        self::coRun(static function (): void {
            $client = new class extends Client {
                public int $attempts = 0;

                public function execute(string $path, array $array): array
                {
                    $this->attempts++;
                    if ($this->attempts > 1) {
                        throw new \LogicException('Cannot retry a cursor read');
                    }
                    $channel = new Channel(1);
                    $channel->pop(1);
                    throw new Exception('Cancelled read', $channel->errCode);
                }
            };
            $buffer = new CursorBuffer($client, 1, CursorBatch::TYPE_MAP);
            $caught = null;
            $cid    = Coroutine::create(static function () use ($client, $buffer, &$caught): void {
                try {
                    $buffer->iterate('rewind', $result);
                } catch (Exception $e) {
                    $caught = $e;
                }
            });
            try {
                $buffer->call('toArray', [], $result);
                self::fail('Concurrent cursor reads must not advance the worker');
            } catch (Exception $e) {
                self::assertStringContainsString('another coroutine', $e->getMessage());
            }
            self::assertTrue(Coroutine::cancel($cid));
            self::assertSame(SWOOLE_CHANNEL_CANCELED, $caught->getCode());
            try {
                $buffer->iterate('next', $result);
                self::fail('Expected a failed cursor');
            } catch (Exception $e) {
                self::assertSame(1, $client->attempts);
            }
        });
    }

    public function testCursorBatches(): void
    {
        if (!CursorBuffer::supported()) {
            self::markTestSkipped('Requires ext-mongodb and mongodb/mongodb');
        }
        self::coRun(static function (): void {
            swoole_get_default_remote_object_client();
            $dir        = swoole_get_default_remote_object_server_dir();
            $client     = new CountingMongoClient('unix://' . $dir . '/remote-object-server.sock', 0, ['api_key' => swoole_get_default_remote_object_api_key()]);
            $name       = 'cursor_' . bin2hex(random_bytes(6));
            $database   = $client->create(MongoClient::class, MONGODB_SERVER_URL)->test;
            $collection = $database->{$name};
            try {
                self::assertSame([], $collection->find()->toArray());
                $docs = [];
                $date = $client->create(UTCDateTime::class, 1234);
                for ($i = 0; $i < 256; $i++) {
                    $docs[] = ['n' => $i, 'data' => ['list' => [$i, $date]]];
                }
                $collection->insertMany($docs);
                $options       = ['sort' => ['n' => 1], 'batchSize' => 37];
                self::checkSingleDocuments($client, $collection);
                self::checkToArray($client, $collection, $options);

                $cursor  = $collection->find([], $options);
                self::assertInstanceOf(RemoteObject::class, $cursor);
                $client->requests = 0;
                $values           = [];
                foreach ($cursor as $key => $doc) {
                    if ($key === 0) {
                        self::assertSame(1, $client->requests);
                        self::assertSame($doc, $cursor->current());
                        self::assertInstanceOf(BSONDocument::class, $doc);
                        self::assertInstanceOf(ObjectId::class, $doc['_id']);
                        self::assertInstanceOf(BSONArray::class, $doc->data->list);
                        self::assertInstanceOf(UTCDateTime::class, $doc->data->list[1]);
                        self::assertSame('1234', (string) $doc->data->list[1]);
                    }
                    $values[$key] = $doc['n'];
                }
                self::assertSame(range(0, 255), $values);
                self::assertSame(3, $client->requests);
                self::assertFalse($cursor->valid());
                self::assertNull($cursor->current());
                self::assertNull($cursor->key());
                self::assertTrue($cursor->isDead());
                self::assertSame(3, $client->requests);
                try {
                    $cursor->next();
                    self::fail('A completed cursor cannot advance');
                } catch (Exception $e) {
                    self::assertSame(\MongoDB\Driver\Exception\RuntimeException::class, $e->getRemoteClass());
                }

                $cursor = $collection->find([], $options);
                $cursor->rewind();
                $cursor->rewind();
                $cursor->next();
                self::assertSame(1, $cursor->current()['n']);
                $cursor->setTypeMap(['root' => 'array']);
                self::assertIsArray($cursor->current());
                $cursor->next();
                self::assertSame(2, $cursor->current()['n']);

                // A getMore error must be delivered after the two remaining documents in the first batch.
                $cursor = $collection->find([], ['batchSize' => 3, 'sort' => ['n' => 1]]);
                $cursor->rewind();
                $database->command(['killCursors' => $name, 'cursors' => [$cursor->getId()]])->toArray();
                $cursor->next();
                self::assertSame(1, $cursor->current()->n);
                $cursor->next();
                self::assertSame(2, $cursor->current()->n);
                try {
                    $cursor->next();
                    self::fail('Expected the cursor to have been killed');
                } catch (Exception $e) {
                    self::assertSame(43, $e->getRemoteCode());
                }

                $custom = $collection->find([], $options);
                $custom->setTypeMap(['root' => 'array']);
                $custom->rewind();
                self::assertIsArray($custom->current());
                self::assertSame(0, $custom->current()['n']);

                $collection->insertMany(array_map(static fn (int $i) => ['n' => $i, 'large' => str_repeat('x', $i === 259 ? 300000 : 150000)], range(256, 260)));
                $cursor           = $collection->aggregate([['$match' => ['n' => ['$gte' => 256]]], ['$sort' => ['n' => 1]]]);
                $client->requests = 0;
                $rows             = $cursor->toArray();
                self::assertSame(range(256, 260), array_column($rows, 'n'));
                self::assertSame(300000, strlen($rows[3]->large));
                self::assertGreaterThanOrEqual(5, $client->requests);

                $cursor = $collection->find([], $options);
                $cursor->rewind();
                $cursor->next();
                try {
                    $cursor->rewind();
                    self::fail('An advanced cursor cannot rewind');
                } catch (Exception $e) {
                    self::assertStringContainsString('rewind', $e->getMessage());
                    self::assertSame(1, $cursor->current()['n']);
                }
            } finally {
                $collection->drop();
            }
        });
    }

    private static function checkSingleDocuments(CountingMongoClient $client, RemoteObject $collection): void
    {
        $client->calls = $client->requests = 0;
        $one           = $collection->findOne(['n' => 5]);
        self::assertInstanceOf(BSONDocument::class, $one);
        self::assertInstanceOf(ObjectId::class, $one['_id']);
        self::assertInstanceOf(BSONArray::class, $one->data->list);
        self::assertSame('1234', (string) $one->data->list[1]);
        self::assertSame(1, $client->calls);
        self::assertSame(0, $client->requests);
        self::assertNull($collection->findOne(['n' => -1]));

        $map    = ['root' => 'array', 'document' => 'object', 'array' => 'array'];
        $mapped = $collection->withOptions(['typeMap' => $map]);
        $one    = $mapped->findOne(options: ['sort' => ['n' => -1]]);
        self::assertIsArray($one);
        self::assertInstanceOf(\stdClass::class, $one['data']);
        self::assertSame(255, $one['data']->list[0]);
        self::assertInstanceOf(\stdClass::class, $mapped->findOne([], ['typeMap' => []]));
        $collection->insertOne(['n' => -1, 'v' => 0]);
        $client->calls = 0;
        $one           = $collection->findOneAndUpdate(
            filter: ['n' => -1],
            update: ['$inc' => ['v' => 1]],
            options: ['returnDocument' => FindOneAndUpdate::RETURN_DOCUMENT_AFTER]
        );
        self::assertInstanceOf(BSONDocument::class, $one);
        self::assertSame(1, $one->v);
        self::assertSame(1, $client->calls);
        $before = $mapped->findOneAndReplace(['n' => -1], ['n' => -1, 'v' => 2]);
        self::assertIsArray($before);
        self::assertSame(1, $before['v']);
        $deleted = $collection->findOneAndDelete(['n' => -1], ['typeMap' => $map, 'projection' => ['_id' => 0, 'v' => 1]]);
        self::assertSame(['v' => 2], $deleted);
        self::assertNull($collection->findOneAndDelete(['n' => -1]));
    }

    private static function checkToArray(CountingMongoClient $client, RemoteObject $collection, array $options): void
    {
        $map    = ['root' => 'array', 'document' => 'object', 'array' => 'array'];
        $mapped = $collection->withOptions(['typeMap' => $map]);
        foreach ([1 => 1, 32 => 1, 129 => 2, 256 => 3] as $limit => $requests) {
            $cursor           = $mapped->find([], ['limit' => $limit] + $options);
            $client->requests = 0;
            $rows             = $cursor->toArray();
            self::assertSame($requests, $client->requests);
            self::assertSame(range(0, $limit - 1), array_column($rows, 'n'));
            self::assertInstanceOf(\stdClass::class, $rows[0]['data']);
            self::assertFalse($cursor->valid());
        }
        $cursor           = $collection->aggregate([['$sort' => ['n' => 1]], ['$limit' => 32]], ['typeMap' => $map]);
        $client->requests = 0;
        $cursor->rewind();
        self::assertSame(0, $cursor->current()['n']);
        self::assertSame(range(0, 31), array_column($cursor->toArray(), 'n'));
        self::assertSame(2, $client->requests);

        $cursor           = $mapped->find([], ['limit' => 32, 'typeMap' => ['root' => 'object']] + $options);
        $client->requests = 0;
        foreach ($cursor as $key => $row) {
            self::assertSame($key, $row->n);
        }
        self::assertSame(2, $client->requests);
    }
}

/** @internal */
final class CountingMongoClient extends Client
{
    public int $requests = 0;

    public int $calls = 0;

    public function execute(string $path, array $array): array
    {
        if ($path === '/call_method') {
            $this->calls++;
        }
        if ($path === '/iterate' || $path === '/offset_get') {
            $this->requests++;
        }
        return parent::execute($path, $array);
    }
}
