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

use Swoole\Kafka\Config\CommonConfig;
use Swoole\Kafka\Exception\SocketException;
use Swoole\Kafka\Socket\StreamSocket;
use Swoole\Kafka\Socket\SwooleSocket;
use Swoole\Tests\TestCase;

/**
 * Serial: wall-clock deadline tests start their own coroutine scheduler.
 *
 * @internal
 * @covers \Swoole\Kafka\Socket\StreamSocket
 * @covers \Swoole\Kafka\Socket\SwooleSocket
 */
class SocketTest extends TestCase
{
    public function testStreamSelectPreservesFractionalTimeouts(): void
    {
        self::coRun(function (): void {
            $socket = new class('127.0.0.1', 1, new CommonConfig()) extends StreamSocket {
                public function wait(array $streams, float $timeout): int|false
                {
                    return $this->select($streams, $timeout);
                }
            };
            $pair = stream_socket_pair(\STREAM_PF_UNIX, \STREAM_SOCK_STREAM, \STREAM_IPPROTO_IP);
            $this->assertIsArray($pair);

            $begin   = microtime(true);
            $result  = $socket->wait([$pair[0]], 0.05);
            $elapsed = microtime(true) - $begin;

            $this->assertSame(0, $result);
            $this->assertGreaterThanOrEqual(0.04, $elapsed);
            $this->assertLessThan(0.5, $elapsed);
            fclose($pair[0]);
            fclose($pair[1]);
        });
    }

    public function testStreamRecvUsesOneTotalDeadline(): void
    {
        self::coRun(function (): void {
            $pair = stream_socket_pair(\STREAM_PF_UNIX, \STREAM_SOCK_STREAM, \STREAM_IPPROTO_IP);
            $this->assertIsArray($pair);
            $socket   = new StreamSocket('127.0.0.1', 1, new CommonConfig());
            $property = new \ReflectionProperty(StreamSocket::class, 'socket');
            $property->setAccessible(true);
            $property->setValue($socket, $pair[0]);
            fwrite($pair[1], 'x');

            $begin = microtime(true);
            try {
                $socket->recv(4, 0.05);
                $this->fail('a partial frame must not wait for four independent timeouts');
            } catch (SocketException $exception) {
                $elapsed = microtime(true) - $begin;
                $this->assertGreaterThanOrEqual(0.04, $elapsed);
                $this->assertLessThan(0.5, $elapsed);
                $this->assertStringContainsString('3 bytes are still needed', $exception->getMessage());
            } finally {
                fclose($pair[1]);
            }
        });
    }

    public function testSwooleSocketWritesTheEntirePayload(): void
    {
        $socket = new SwooleSocket('127.0.0.1', 1, new CommonConfig());
        $client = new ShortWriteClient(1024);
        $this->setCoroutineClient($socket, $client);
        $payload = random_bytes(8192);

        $this->assertSame(\strlen($payload), $socket->send($payload, 1));
        $this->assertSame($payload, $client->written);
        $this->assertGreaterThan(1, \count($client->sendTimeouts));
        $this->assertFalse($client->closed);
        for ($i = 1; $i < \count($client->sendTimeouts); $i++) {
            $this->assertLessThanOrEqual($client->sendTimeouts[$i - 1], $client->sendTimeouts[$i]);
        }
    }

    public function testExpiredDeadlineStopsPartialReadsAndWrites(): void
    {
        foreach (['send', 'recv'] as $method) {
            $socket = new SwooleSocket('127.0.0.1', 1, new CommonConfig());
            $client = new ShortWriteClient(1, null, 20000);
            $this->setCoroutineClient($socket, $client);
            try {
                if ($method === 'send') {
                    $socket->send('abc', 0.005);
                } else {
                    $socket->recv(3, 0.005);
                }
                $this->fail('The total timeout expired after the first partial operation');
            } catch (SocketException $e) {
                $this->assertStringContainsString('Timed out', $e->getMessage());
                $this->assertCount(1, $method === 'send' ? $client->sendTimeouts : $client->receiveTimeouts);
                $this->assertTrue($client->closed);
            }
        }
    }

    public function testSwooleSocketClosesAfterAPartialWriteFailure(): void
    {
        $socket = new SwooleSocket('127.0.0.1', 1, new CommonConfig());
        $client = new ShortWriteClient(1024, 1024);
        $this->setCoroutineClient($socket, $client);

        try {
            $socket->send(random_bytes(8192), 1);
            $this->fail('a partial write must not be reported as success');
        } catch (SocketException $exception) {
            $this->assertStringContainsString('1024 of 8192 bytes', $exception->getMessage());
            $this->assertTrue($client->closed);
        }
    }

    public function testSwooleSocketReceivesWithTheRemainingDeadline(): void
    {
        $socket = new SwooleSocket('127.0.0.1', 1, new CommonConfig());
        $client = new ShortWriteClient(1024);
        $this->setCoroutineClient($socket, $client);

        try {
            $socket->recv(4, 1);
            $this->fail('a closed partial frame must fail');
        } catch (SocketException) {
            $this->assertCount(2, $client->receiveTimeouts);
            $this->assertLessThanOrEqual($client->receiveTimeouts[0], $client->receiveTimeouts[1]);
        }
    }

    public function testStreamFrameLimitIsConfigurable(): void
    {
        $socket = new StreamSocket('127.0.0.1', 1, (new CommonConfig())->setMaxFrameLength(4));

        $this->expectException(SocketException::class);
        $this->expectExceptionMessage('Invalid length 5 given');
        $socket->recv(5);
    }

    public function testStreamUriBracketsAnIpv6Literal(): void
    {
        $socket = new class('::1', 9092, new CommonConfig()) extends StreamSocket {
            public function uri(): string
            {
                return $this->getURI();
            }
        };

        $this->assertSame('tcp://[::1]:9092', $socket->uri());
    }

    private function setCoroutineClient(SwooleSocket $socket, ShortWriteClient $client): void
    {
        $property = new \ReflectionProperty(SwooleSocket::class, 'socket');
        $property->setAccessible(true);
        $property->setValue($socket, $client);
    }
}

class ShortWriteClient
{
    public string $written = '';

    public array $sendTimeouts = [];

    public array $receiveTimeouts = [];

    public bool $closed = false;

    public int $errCode = 111;

    public string $errMsg = 'closed';

    private int $reads = 0;

    public function __construct(private int $maxWrite, private ?int $failAfter = null, private int $delay = 0)
    {
    }

    public function send(string $data, float $timeout): int|false
    {
        $this->sendTimeouts[] = $timeout;
        if ($this->delay > 0) {
            usleep($this->delay);
        }
        if ($this->failAfter !== null && \strlen($this->written) >= $this->failAfter) {
            return false;
        }
        $length = min($this->maxWrite, \strlen($data));
        if ($this->failAfter !== null) {
            $length = min($length, $this->failAfter - \strlen($this->written));
        }
        if ($length <= 0) {
            return false;
        }
        $this->written .= substr($data, 0, $length);

        return $length;
    }

    public function recv(float $timeout): string|false
    {
        $this->receiveTimeouts[] = $timeout;
        if ($this->delay > 0) {
            usleep($this->delay);
        }

        return ++$this->reads === 1 ? 'ab' : false;
    }

    public function close(): bool
    {
        $this->closed = true;

        return true;
    }
}
