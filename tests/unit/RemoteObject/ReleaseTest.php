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
use Swoole\Coroutine\Http\Server as HttpServer;
use Swoole\RemoteObject\Client;
use Swoole\RemoteObject\Context;
use Swoole\RemoteObject\Exception;
use Swoole\Tests\TestCase;

/**
 * @internal
 * @covers \Swoole\RemoteObject\Client
 * @covers \Swoole\RemoteObject\Context
 * @covers \Swoole\RemoteObject\Server
 */
final class ReleaseTest extends TestCase
{
    public function testReleaseAfterArgumentAndTargetUse(): void
    {
        self::coRun(static function (): void {
            $client = swoole_get_default_remote_object_client();
            $date   = $client->create(\DateTimeImmutable::class, '2026-01-01');
            self::releaseBatch($client, $date->getObjectId());
            self::assertSame('2026', $client->call('date_format', $date, 'Y'));
            self::assertSame([], self::queue($client));
            try {
                $date->format('Y');
                self::fail('The argument was not released');
            } catch (Exception $e) {
                self::assertStringContainsString('not found', $e->getMessage());
            }

            $target = $client->create(\ArrayObject::class, [1, 2]);
            self::releaseBatch($client, $target->getObjectId());
            self::assertSame(2, count($target));
            self::assertSame([], self::queue($client));
            $receiver = $client->create(\stdClass::class);
            self::releaseBatch($client, $receiver->getObjectId());
            try {
                $receiver->missingMethod();
                self::fail('Expected an application error');
            } catch (Exception $e) {
                self::assertSame(\Error::class, $e->getRemoteClass());
            }
            self::assertSame([], self::queue($client));
        });
    }

    public function testReleaseIsConnectionScopedAndValidatedBeforeDispatch(): void
    {
        self::coRun(static function (): void {
            $client = swoole_get_default_remote_object_client();
            $other  = swoole_get_default_remote_object_client();
            $object = $client->create(\ArrayObject::class, [1]);
            $id     = $object->getObjectId();
            self::releaseBatch($other, $id);
            self::assertTrue($other->ping());
            self::assertSame([], self::queue($other));
            self::assertSame(1, count($object));
            foreach ([[$id, 0], [$id, '2'], array_fill(0, 17, $id)] as $invalid) {
                try {
                    $client->execute('/call_method', [
                        'object' => $id, 'method' => 'append', 'args' => serialize([2]), 'release' => serialize($invalid),
                    ]);
                    self::fail('Expected release validation failure');
                } catch (Exception $e) {
                    self::assertSame(Exception::class, $e->getRemoteClass());
                }
                self::assertSame(1, count($object));
            }
        });
    }

    public function testReleasesDuringRequestBelongToNextBatch(): void
    {
        self::coRun(static function (): void {
            $seen   = [];
            $start  = new Channel(1);
            $resume = new Channel(1);
            $done   = new Channel(1);
            $http   = new HttpServer('127.0.0.1', 0);
            $http->handle('/', static function ($req, $res) use (&$seen, $start, $resume): void {
                $seen[] = Context::decode($req->post['release']);
                if (count($seen) === 1) {
                    $start->push(true);
                    $resume->pop(2);
                }
                $res->end(serialize(['code' => 0, 'released' => true]));
            });
            Coroutine::create(static function () use ($http): void { $http->start(); });
            try {
                $client = new Client('127.0.0.1', $http->port);
                self::releaseBatch($client, 1);
                $client->release(1);
                Coroutine::create(static function () use ($client, $done): void { $done->push($client->ping()); });
                self::assertTrue($start->pop(2));
                $client->release(9);
                $resume->push(true);
                self::assertTrue($done->pop(2));
                self::assertSame([9 => 9], self::queue($client));
                self::releaseBatch($client, 9);
                self::assertSame(['code' => 0], $client->execute('/ping', []));
                self::assertSame([range(1, 8), range(9, 16)], $seen);
                self::assertSame([], self::queue($client));
            } finally {
                $http->shutdown();
            }
        });
    }

    public function testLostReplyAndLegacyFallback(): void
    {
        self::coRun(static function (): void {
            $seen  = [];
            $flush = new Channel(1);
            $http  = new HttpServer('127.0.0.1', 0);
            $http->handle('/', static function ($req, $res) use (&$seen, $flush): void {
                $path   = $req->server['request_uri'];
                $ids    = $req->post['release'] ?? $req->post['objects'] ?? null;
                $seen[] = [$path, $ids === null ? [] : Context::decode($ids)];
                $res->end(count($seen) === 1 ? 'broken' : serialize(['code' => 0]));
                if ($path === '/destroy_batch') {
                    $flush->push(true);
                }
            });
            Coroutine::create(static function () use ($http): void { $http->start(); });
            try {
                $client = new Client('127.0.0.1', $http->port);
                self::releaseBatch($client, 3);
                try {
                    $client->call('writeOnce');
                    self::fail('Expected malformed response');
                } catch (Exception $e) {
                    self::assertStringContainsString('Malformed', $e->getMessage());
                }
                self::assertSame(range(3, 10), array_values(self::queue($client)));
                self::assertTrue($client->ping());
                self::assertTrue($client->ping());
                self::assertTrue($flush->pop(2));
                self::assertSame([
                    ['/call_function', range(3, 10)], ['/ping', range(3, 10)], ['/ping', []], ['/destroy_batch', range(3, 10)],
                ], $seen);
            } finally {
                $http->shutdown();
            }
        });
    }

    public function testBatchLimitAndIdleTimer(): void
    {
        self::coRun(static function (): void {
            $seen  = [];
            $flush = new Channel(2);
            $http  = new HttpServer('127.0.0.1', 0);
            $http->handle('/', static function ($req, $res) use (&$seen, $flush): void {
                $path   = $req->server['request_uri'];
                $seen[] = [$path, isset($req->post['release'])];
                $res->end(serialize(['code' => 0]));
                if ($path === '/destroy_batch') {
                    $flush->push(Context::decode($req->post['objects']));
                }
            });
            Coroutine::create(static function () use ($http): void { $http->start(); });
            try {
                $client = new Client('127.0.0.1', $http->port);
                self::releaseBatch($client, 1);
                self::releaseBatch($client, 9);
                self::assertSame([], self::queue($client));
                self::assertSame(range(1, 16), $flush->pop(2));
                $client->release(17);
                self::assertTrue($client->ping());
                self::assertSame([17], $flush->pop(2));
                self::assertSame([['/destroy_batch', false], ['/ping', false], ['/destroy_batch', false]], $seen);
            } finally {
                $http->shutdown();
            }
        });
    }

    private static function releaseBatch(Client $client, int $first): void
    {
        foreach (range($first, $first + 7) as $id) {
            $client->release($id);
        }
    }

    private static function queue(Client $client): array
    {
        return (new \ReflectionProperty(Client::class, 'releaseQueue'))->getValue($client);
    }
}
