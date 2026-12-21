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

use MongoDB\Client as MongoClient;
use Swoole\Coroutine;
use Swoole\Coroutine\Channel;
use Swoole\RemoteObject;
use Swoole\RemoteObject\Client;
use Swoole\RemoteObject\Exception;
use Swoole\Tests\TestCase;

/**
 * @internal
 * @covers \Swoole\MongoDB\SelectionCache
 * @covers \Swoole\RemoteObject\Adapter
 */
final class MongoDBSelectionTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        if (!extension_loaded('mongodb') || !class_exists(MongoClient::class)) {
            self::markTestSkipped('Requires ext-mongodb and mongodb/mongodb');
        }
    }

    public function testDefaultSelections(): void
    {
        self::coRun(static function (): void {
            $transport  = self::transport();
            $client     = $transport->create(MongoClient::class, MONGODB_SERVER_URL);
            $database   = $client->test;
            $collection = $database->items;
            self::assertSame(0, $transport->calls);
            self::assertSame($database, $client->selectDatabase('test'));
            self::assertSame($database, $client->selectDatabase(databaseName: 'test', options: []));
            self::assertSame($collection, $client->test->items);
            self::assertSame($collection, $database->selectCollection('items'));
            self::assertSame($collection, $client->selectCollection(collectionName: 'items', databaseName: 'test'));
            self::assertSame($collection, $client->selectCollection('test', 'items', []));
            self::assertSame(2, $transport->calls);
            self::assertSame($database, $client->getDatabase('test'));
            self::assertSame($collection, $client->getCollection('test', 'items'));
            self::assertSame($collection, $database->getCollection('items'));
            self::assertNotSame($collection, $client->other->items);
            self::assertNotSame($collection, $transport->create(MongoClient::class, MONGODB_SERVER_URL)->test->items);
            $opts = ['typeMap' => ['root' => 'array']];
            self::assertNotSame($database, $client->selectDatabase('test', $opts));
            self::assertNotSame($collection, $client->selectCollection('test', 'items', $opts));
            self::assertNotSame($collection, $database->selectCollection('items', $opts));
            self::assertNotSame($collection, $collection->withOptions($opts));
            self::assertSame($collection, $client->test->items);
            self::assertNotSame($collection->find(), $collection->find());
            $clone = clone $collection;
            self::assertNotSame($collection->getObjectId(), $clone->getObjectId());
            self::assertSame('items', $clone->getCollectionName());
            self::assertSame('items', $collection->getCollectionName());

            try {
                $client->{'invalid.db'};
                self::fail('Invalid database names must be rejected at selection time');
            } catch (Exception $e) {
                self::assertSame(\MongoDB\Exception\InvalidArgumentException::class, $e->getRemoteClass());
            }

            $name     = 'selection_' . bin2hex(random_bytes(6));
            $selected = $client->selectCollection('test', $name);
            try {
                self::assertSame($selected, $client->test->{$name});
                $transport->calls = 0;
                $id               = $client->test->{$name}->insertOne(['n' => 1])->getInsertedId();
                self::assertSame(1, $client->test->{$name}->findOne(['_id' => $id])->n);
                self::assertSame(2, $transport->calls);
                self::assertIsArray($database->selectCollection($name, $opts)->findOne());
                self::assertIsArray($client->selectDatabase('test', $opts)->{$name}->findOne());
            } finally {
                $selected->drop();
            }
        });
    }

    public function testEvictionAndLifetime(): void
    {
        self::coRun(static function (): void {
            $transport = self::transport();
            $client    = $transport->create(MongoClient::class, MONGODB_SERVER_URL);
            $db        = $client->test;
            $first     = \WeakReference::create($db->selectCollection('first'));
            $held      = $db->selectCollection('held');
            for ($i = 0; $i < 64; $i++) {
                $db->selectCollection("col{$i}");
            }
            self::assertNull($first->get());
            self::assertNotSame($held, $db->held);
            self::assertSame('held', $held->getCollectionName());
            $old = \WeakReference::create($client->old);
            for ($i = 0; $i < 16; $i++) {
                $client->selectDatabase("db{$i}");
            }
            self::assertNull($old->get());
            self::assertSame('test', $db->getDatabaseName());
            $last = \WeakReference::create($client->test->last);
            unset($db, $client);
            self::assertNull($last->get());
        });
    }

    public function testEvictionDoesNotReleaseInsidePropertyRead(): void
    {
        self::coRun(static function (): void {
            $transport = self::transport();
            $client    = $transport->create(MongoClient::class, MONGODB_SERVER_URL);
            $db        = $client->test;
            $id        = $db->old->getObjectId();
            for ($i = 0; $i < 64; $i++) {
                $db->{"item{$i}"};
            }
            self::assertNotContains($id, $transport->released);
            Coroutine::sleep(0.01);
            self::assertContains($id, $transport->released);
        });
    }

    public function testConcurrentSelection(): void
    {
        self::coRun(static function (): void {
            $transport = self::transport();
            $client    = $transport->create(MongoClient::class, MONGODB_SERVER_URL);
            $results   = new Channel(2);
            for ($i = 0; $i < 2; $i++) {
                Coroutine::create(static function () use ($client, $results): void {
                    $items = $client->test->items;
                    self::assertSame('items', $items->getCollectionName());
                    $results->push($items);
                });
            }
            $first = $results->pop(2);
            self::assertInstanceOf(RemoteObject::class, $first);
            self::assertSame($first, $results->pop(2));
            self::assertSame($first, $client->test->items);
            self::assertSame(3, $transport->calls);
        });
    }

    public function testCancelledWaiterDoesNotCancelSelection(): void
    {
        self::coRun(static function (): void {
            $transport = self::transport();
            $client    = $transport->create(MongoClient::class, MONGODB_SERVER_URL);
            $gate      = $transport->gate = new Channel(1);
            $done      = new Channel(1);
            Coroutine::create(static function () use ($client, $done): void {
                $done->push($client->test->items->getObjectId());
            });
            $cancelled = null;
            $cid       = Coroutine::create(static function () use ($client, &$cancelled): void {
                try {
                    $client->test->items->getObjectId();
                } catch (Exception $e) {
                    $cancelled = $e->getCode();
                }
            });
            self::assertTrue(Coroutine::cancel($cid));
            self::assertSame(SWOOLE_CHANNEL_CANCELED, $cancelled);
            $gate->push(true);
            self::assertSame($done->pop(2), $client->test->items->getObjectId());
            self::assertSame(1, $transport->calls);
        });
    }

    public function testReconnectInvalidatesSelections(): void
    {
        self::coRun(static function (): void {
            $transport = self::transport();
            $client    = $transport->create(MongoClient::class, MONGODB_SERVER_URL);
            $held      = $client->test->selectCollection('held');
            $cached    = \WeakReference::create($client->test->selectCollection('items'));
            $http      = (new \ReflectionProperty(Client::class, 'client'))->getValue($transport);
            $http->close();
            self::assertTrue($transport->ping());
            try {
                $client->test->items;
                self::fail('Selections must not cross connections');
            } catch (Exception $e) {
                self::assertStringContainsString('connection', $e->getMessage());
            }
            self::assertNull($cached->get());
            $transport->calls = 0;
            try {
                $held->getCollectionName();
                self::fail('Held collections must expire with their connection');
            } catch (Exception $e) {
                self::assertSame(0, $transport->calls);
            }
            $fresh = $transport->create(MongoClient::class, MONGODB_SERVER_URL);
            self::assertSame('items', $fresh->test->items->getCollectionName());
        });
    }

    private static function transport(): SelectionTransport
    {
        swoole_get_default_remote_object_client();
        $dir = swoole_get_default_remote_object_server_dir();
        return new SelectionTransport('unix://' . $dir . '/remote-object-server.sock', 0, ['api_key' => swoole_get_default_remote_object_api_key()]);
    }
}

/** @internal */
final class SelectionTransport extends Client
{
    public int $calls = 0;

    public ?Channel $gate = null;

    public array $released = [];

    public function release(int $objectId): void
    {
        $this->released[] = $objectId;
        parent::release($objectId);
    }

    public function execute(string $path, array $array): array
    {
        if ($path === '/call_method' || $path === '/read_property') {
            $this->calls++;
            if ($this->gate !== null) {
                $gate       = $this->gate;
                $this->gate = null;
                $gate->pop(2);
            }
        }
        return parent::execute($path, $array);
    }
}
