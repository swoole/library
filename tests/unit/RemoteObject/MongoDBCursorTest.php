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
use Swoole\Coroutine;
use Swoole\Coroutine\Channel;
use Swoole\MongoDB\CursorBatch;
use Swoole\MongoDB\CursorBuffer;
use Swoole\RemoteObject;
use Swoole\RemoteObject\Client;
use Swoole\RemoteObject\Exception;
use Swoole\Tests\TestCase;

/**
 * @internal
 * @covers \Swoole\MongoDB\CursorBatch
 * @covers \Swoole\MongoDB\CursorBuffer
 */
final class MongoDBCursorTest extends TestCase
{
    public function testFiniteCursorSelection(): void
    {
        if (!CursorBuffer::supported()) {
            self::markTestSkipped('Requires ext-mongodb and mongodb/mongodb');
        }
        $collection = (new MongoClient(MONGODB_SERVER_URL))->test->cursor;
        self::assertTrue(CursorBatch::supports($collection, 'find', []));
        self::assertTrue(CursorBatch::supports($collection, 'aggregate', [[['$match' => ['i' => 1]]]]));
        self::assertFalse(CursorBatch::supports($collection, 'aggregate', [[['$changeStream' => []]]]));
        self::assertFalse(CursorBatch::supports($collection, 'find', [[], ['cursorType' => Find::TAILABLE_AWAIT]]));
        self::assertFalse(CursorBatch::supports($collection, 'find', ['options' => ['cursorType' => Find::TAILABLE]]));
        self::assertFalse(CursorBatch::supports($collection, 'find', [[], ['typeMap' => ['root' => 'array']]]));
        self::assertFalse(CursorBatch::supports($collection->withOptions(['typeMap' => ['root' => 'array']]), 'find', []));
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
            $buffer = new CursorBuffer();
            $caught = null;
            $cid    = Coroutine::create(static function () use ($client, $buffer, &$caught): void {
                try {
                    $buffer->iterate('rewind', $client, 1);
                } catch (Exception $e) {
                    $caught = $e;
                }
            });
            self::assertTrue(Coroutine::cancel($cid));
            self::assertSame(SWOOLE_CHANNEL_CANCELED, $caught->getCode());
            try {
                $buffer->iterate('next', $client, 1);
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
            $dir    = swoole_get_default_remote_object_server_dir();
            $client = new class('unix://' . $dir . '/remote-object-server.sock', 0, ['api_key' => swoole_get_default_remote_object_api_key()]) extends Client {
                public int $requests = 0;

                public function execute(string $path, array $array): array
                {
                    if ($path === '/iterate' || $path === '/offset_get') {
                        $this->requests++;
                    }
                    return parent::execute($path, $array);
                }
            };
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
                $options = ['sort' => ['n' => 1], 'batchSize' => 37];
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
}
