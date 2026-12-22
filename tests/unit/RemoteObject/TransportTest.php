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
use Swoole\Coroutine\Http\Client as HttpClient;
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
final class TransportTest extends TestCase
{
    public function testBinaryArgumentsAndAttachedReleases(): void
    {
        self::coRun(static function (): void {
            $client      = swoole_get_default_remote_object_client();
            $data        = str_repeat("\0\xff\r\n&=+%\n", 8192);
            $array       = $client->create(\ArrayObject::class);
            $key         = "a+b&c\n%00";
            $array[$key] = $data;
            self::assertSame($data, $array[$key]);

            $objects = [];
            for ($i = 0; $i < 8; $i++) {
                $objects[] = $client->create(\stdClass::class);
            }
            unset($objects);
            self::assertSame(strrev($data), $client->call('strrev', $data));
            self::assertSame([], (new \ReflectionProperty(Client::class, 'releaseQueue'))->getValue($client));
            self::assertSame(3, $client->call('strlen', 'abc'));
        });
    }

    public function testCapabilityBelongsToOneConnectionAndWritesAreNeverReplayed(): void
    {
        self::coRun(static function (): void {
            $http = new HttpServer('127.0.0.1', 0);
            $seen = [];
            $http->handle('/', static function ($request, $response) use (&$seen): void {
                $seen[] = [$request->server['request_uri'], isset($request->post['args'])];
                if (count($seen) === 1) {
                    $response->header(Context::RAW_HEADER, Context::RAW_PREFIX);
                }
                $response->end(count($seen) === 3 ? 'broken' : serialize(['code' => 0, 'result' => 1]));
            });
            Coroutine::create(static function () use ($http): void { $http->start(); });
            try {
                $client = new Client('127.0.0.1', $http->port);
                $data   = str_repeat('x', 8192);
                self::assertSame(1, $client->call('write', $data));
                self::assertSame(1, $client->call('write', 'small'));
                try {
                    $client->call('write', $data);
                    self::fail('Expected malformed response');
                } catch (Exception $e) {
                    self::assertStringContainsString('Malformed serialized remote object data', $e->getMessage());
                }
                (new \ReflectionProperty(Client::class, 'client'))->getValue($client)->close();
                self::assertSame(1, $client->call('write', $data));
                self::assertSame(1, $client->call('write', $data));
                self::assertSame([
                    ['/call_function', true], ['/call_function', true],
                    ['/raw-v1/call_function', false],
                    ['/call_function', true], ['/call_function', true],
                ], $seen);
            } finally {
                $http->shutdown();
            }
        });
    }

    public function testPinnedRequestCannotStartANewConnection(): void
    {
        self::coRun(static function (): void {
            swoole_get_default_remote_object_client();
            $http    = new HttpClient('unix://' . swoole_get_default_remote_object_server_dir() . '/remote-object-server.sock', 0);
            $headers = ['x-api-key' => swoole_get_default_remote_object_api_key()];
            $http->setHeaders($headers);
            self::assertTrue($http->post('/ping', []));
            self::assertSame('1', $http->headers[Context::PIN_HEADER]);
            $http->setHeaders($headers + [Context::PIN_HEADER => '1']);
            self::assertTrue($http->post('/ping', []));
            self::assertSame(0, Context::decode($http->body)['code']);
            $http->close();
            self::assertTrue($http->post('/call_method', ['object' => 1, 'method' => 'append', 'args' => serialize([1])]));
            self::assertSame(-4, Context::decode($http->body)['code']);
        });
    }

    public function testMalformedBodyRejectedBeforeDispatch(): void
    {
        self::coRun(static function (): void {
            swoole_get_default_remote_object_client();
            $http = new HttpClient('unix://' . swoole_get_default_remote_object_server_dir() . '/remote-object-server.sock', 0);
            $http->setHeaders(['x-api-key' => swoole_get_default_remote_object_api_key()]);
            self::assertTrue($http->post('/ping', []));
            self::assertSame('/raw-v1', $http->headers['x-swoole-raw']);
            foreach (['args', "unknown\n\nabc", "args\nargs=one\ntwo"] as $body) {
                self::assertTrue($http->post('/raw-v1/ping', $body));
                self::assertSame(-2, Context::decode($http->body)['code']);
            }
            self::assertTrue($http->post('/ping', []));
            self::assertSame(0, Context::decode($http->body)['code']);
        });
    }
}
