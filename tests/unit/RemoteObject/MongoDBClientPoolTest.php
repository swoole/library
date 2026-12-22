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

use Swoole\Coroutine;
use Swoole\Coroutine\Channel;
use Swoole\MongoDB\Client;
use Swoole\MongoDB\ClientPool;
use Swoole\RemoteObject;
use Swoole\RemoteObject\Client as Transport;
use Swoole\Tests\TestCase;

/**
 * @internal
 * @covers \Swoole\MongoDB\ClientPool
 * @covers \Swoole\MongoDB\ClientSlot
 */
final class MongoDBClientPoolTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        if (!extension_loaded('mongodb') || !class_exists(\MongoDB\Client::class)) {
            self::markTestSkipped('Requires ext-mongodb and mongodb/mongodb');
        }
    }

    public function testNestedCallsAndCursorStayOnOneClient(): void
    {
        self::coRun(static function (): void {
            $pool = new ClientPool(1, MONGODB_SERVER_URL);
            $name = 'pool_' . bin2hex(random_bytes(6));
            $id   = $pool->withClient(static function (Client $client) use ($pool, $name): string {
                $collection = $client->test->{$name};
                try {
                    $collection->insertMany([['n' => 1], ['n' => 2]]);
                    $session = $client->startSession();
                    try {
                        $cursor = $pool->withClient(static function (Client $nested) use ($client, $collection, $session, $name) {
                            self::assertSame($client, $nested);
                            self::assertSame($collection, $nested->test->{$name});
                            return $collection->find([], ['session' => $session, 'batchSize' => 1, 'sort' => ['n' => 1]]);
                        }, 0.1);
                        self::assertSame([1, 2], array_map(static fn ($row) => $row->n, $cursor->toArray()));
                    } finally {
                        $session->endSession();
                    }
                } finally {
                    $collection->drop();
                }
                return self::transport($client)->getId();
            });
            self::assertSame($id, $pool->withClient(static fn ($c) => self::transport($c)->getId()));
            $pool->close();
        });
    }

    public function testConcurrentLoansUseIndependentTransports(): void
    {
        self::coRun(static function (): void {
            $pool   = new ClientPool(2, MONGODB_SERVER_URL);
            $result = new Channel(1);
            $pool->withClient(static function (Client $first) use ($pool, $result): void {
                Coroutine::create(static function () use ($pool, $result): void {
                    $result->push($pool->withClient(static fn ($c) => self::transport($c)->getId(), 1));
                });
                $id = $result->pop(3);
                self::assertIsString($id);
                self::assertNotSame(self::transport($first)->getId(), $id);
            });
            $pool->close();
        });
    }

    public function testTimeoutCancellationAndCloseWakeWaiters(): void
    {
        self::coRun(static function (): void {
            $pool     = new ClientPool(1, MONGODB_SERVER_URL);
            $messages = new Channel(1);
            $wait     = static function (float $timeout = -1) use ($pool, $messages): void {
                try {
                    $pool->withClient(static fn () => self::fail('Unexpected checkout'), $timeout);
                } catch (\RuntimeException $e) {
                    $messages->push($e->getMessage());
                }
            };
            $pool->withClient(static function (Client $client) use ($pool, $messages, $wait): void {
                Coroutine::create($wait, 0.01);
                self::assertStringContainsString('No connection', $messages->pop(2));
                $cid = Coroutine::create($wait);
                self::assertTrue(Coroutine::cancel($cid));
                self::assertStringContainsString('Canceled', $messages->pop(2));
                Coroutine::create($wait);
                $pool->close();
                self::assertStringContainsString('closed', $messages->pop(2));
                self::assertTrue(self::transport($client)->ping());
            });
            $pool->close();
        });
    }

    public function testSequentialLoansKeepTheirWorkerAndSessionAfterOtherBorrowersExit(): void
    {
        self::coRun(static function (): void {
            $pool    = new ClientPool(2, MONGODB_SERVER_URL);
            $first   = $pool->get();
            $session = $pool->withClient(static fn ($client) => $client->startSession());
            $done    = new Channel(1);
            Coroutine::create(static function () use ($pool, $first, $done): void {
                Coroutine::defer(static fn () => $done->push(true));
                self::assertNotSame($first, $pool->get(1));
                self::assertFalse(self::transport($first)->ping());
            });
            self::assertTrue($done->pop(3));
            self::assertSame($first, $pool->get());
            self::assertSame($first, $pool->withClient(static fn ($client) => $client));
            $rows = $pool->withClient(static fn ($client) => $client->test->items->find(
                ['_id' => 'unused'], ['session' => $session, 'limit' => 1]
            )->toArray());
            self::assertIsArray($rows);
            $session->endSession();
            $pool->close();
        });
    }

    public function testNextCoroutineCanReuseTheConnectionOnlyAfterExit(): void
    {
        self::coRun(static function (): void {
            $pool   = new ClientPool(1, MONGODB_SERVER_URL);
            $ready  = new Channel(1);
            $resume = new Channel(1);
            Coroutine::create(static function () use ($pool, $ready, $resume): void {
                $id = $pool->withClient(static fn ($client) => self::transport($client)->getId());
                $ready->push($id);
                $resume->pop(3);
                self::assertSame($id, self::transport($pool->get())->getId());
            });
            $id = $ready->pop(2);
            try {
                $pool->get(0.01);
                self::fail('The first coroutine still owns its connection');
            } catch (\RuntimeException $e) {
                self::assertStringContainsString('No connection', $e->getMessage());
            }
            $resume->push(true);
            $transport = self::transport($pool->get(2));
            self::assertSame($id, $transport->getId());
            self::assertTrue($transport->ping());
            $pool->close();
        });
    }

    public function testLostConnectionFailsUntilTheCoroutineExits(): void
    {
        self::coRun(static function (): void {
            $pool = new ClientPool(1, MONGODB_SERVER_URL);
            $done = new Channel(1);
            Coroutine::create(static function () use ($pool, $done): void {
                $transport = self::transport($pool->get());
                (new \ReflectionProperty(Transport::class, 'client'))->getValue($transport)->close();
                self::assertFalse($transport->ping());
                try {
                    $pool->withClient(static fn () => self::fail('Switched to another worker'));
                    self::fail('Expected lost connection');
                } catch (\RuntimeException $e) {
                    self::assertStringContainsString('lost', $e->getMessage());
                }
                $done->push($transport->getId());
            });
            $id = $done->pop(3);
            self::assertIsString($id);
            self::assertNotSame($id, self::transport($pool->get(1))->getId());
            $pool->close();
        });
    }

    public function testCallbackFailureKeepsBindingUntilExitAndDoesNotReplay(): void
    {
        self::coRun(static function (): void {
            $pool = new ClientPool(1, MONGODB_SERVER_URL);
            $done = new Channel(1);
            Coroutine::create(static function () use ($pool, $done): void {
                $first = $pool->get();
                $calls = 0;
                try {
                    $pool->withClient(static function () use (&$calls): void {
                        $calls++;
                        throw new \RuntimeException('stop');
                    });
                    self::fail('Expected callback error');
                } catch (\RuntimeException $e) {
                    self::assertSame('stop', $e->getMessage());
                }
                self::assertSame(1, $calls);
                self::assertSame($first, $pool->get());
                $done->push(self::transport($first)->getId());
            });
            $id = $done->pop(3);
            self::assertIsString($id);
            self::assertNotSame($id, self::transport($pool->get(1))->getId());
            $pool->close();
        });
    }

    public function testCancelledOwnerDoesNotLeaveTheClientInUse(): void
    {
        self::coRun(static function (): void {
            $pool  = new ClientPool(1, MONGODB_SERVER_URL);
            $ready = new Channel(1);
            $wait  = new Channel(1);
            $cid   = Coroutine::create(static function () use ($pool, $ready, $wait): void {
                $pool->withClient(static function (Client $c) use ($ready, $wait): void {
                    $ready->push(self::transport($c)->getId());
                    $wait->pop(3);
                });
            });
            $id = $ready->pop(2);
            self::assertIsString($id);
            Coroutine::sleep(0.001);
            self::assertTrue(Coroutine::cancel($cid));
            self::assertNotSame($id, $pool->withClient(static fn ($c) => self::transport($c)->getId(), 1));
            $pool->close();
        });
    }

    public function testConfiguredSingleTransportCannotBeSharedByPoolMembers(): void
    {
        $options = swoole_library_get_options();
        try {
            swoole_library_set_option('mongodb_remote_object_client', new Transport());
            $this->expectException(\InvalidArgumentException::class);
            new ClientPool(2);
        } finally {
            swoole_library_set_options($options);
        }
    }

    private static function transport(Client $client): Transport
    {
        $root = (new \ReflectionProperty(Client::class, 'client'))->getValue($client);
        return (new \ReflectionProperty(RemoteObject::class, 'client'))->getValue($root);
    }
}
