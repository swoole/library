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

use Swoole\Coroutine;
use Swoole\Kafka\Client\ClientInterface;
use Swoole\Kafka\Client\SwooleClient;
use Swoole\Kafka\Client\SyncClient;
use Swoole\Kafka\Config\CommonConfig;
use Swoole\Kafka\Exception\KafkaErrorException;
use Swoole\Kafka\Exception\SocketException;
use Swoole\Kafka\Protocol\ApiKeys;
use Swoole\Kafka\Protocol\ApiVersions\ApiVersionsRequest;
use Swoole\Kafka\Protocol\ApiVersions\ApiVersionsResponseKey;
use Swoole\Kafka\Protocol\ErrorCode;
use Swoole\Kafka\Protocol\Heartbeat\HeartbeatRequest;
use Swoole\Kafka\Protocol\Heartbeat\HeartbeatResponse;
use Swoole\Kafka\Socket\SocketInterface;
use Swoole\Kafka\Util\KafkaUtil;
use Swoole\Tests\TestCase;

/**
 * @internal
 * @covers \Swoole\Kafka\Client\SyncClient
 * @covers \Swoole\Kafka\KafkaUtil
 */
class RetryTest extends TestCase
{
    public function testRetryReconnectsOnceForACoordinatorError(): void
    {
        $failed = (new HeartbeatResponse())->setErrorCode(ErrorCode::NOT_COORDINATOR);
        $ok     = (new HeartbeatResponse())->setErrorCode(ErrorCode::NONE);
        $client = $this->createMock(ClientInterface::class);
        $client->expects($this->exactly(2))->method('sendRecv')->willReturnOnConsecutiveCalls($failed, $ok);
        $client->expects($this->once())->method('close');
        $client->expects($this->once())->method('connect');
        $client->expects($this->never())->method('downgradeApiVersion');

        $result = KafkaUtil::retry($client, new HeartbeatRequest(), 1);

        $this->assertSame(ErrorCode::NONE, $result->getErrorCode());
    }

    public function testUnsupportedVersionLowersTheApiVersionWithoutDroppingTheConnection(): void
    {
        $failed = (new HeartbeatResponse())->setErrorCode(ErrorCode::UNSUPPORTED_VERSION);
        $ok     = (new HeartbeatResponse())->setErrorCode(ErrorCode::NONE);
        $client = $this->createMock(ClientInterface::class);
        $client->expects($this->exactly(2))->method('sendRecv')->willReturnOnConsecutiveCalls($failed, $ok);
        $client->expects($this->once())->method('downgradeApiVersion')->with(ApiKeys::PROTOCOL_HEARTBEAT)->willReturn(true);
        $client->expects($this->never())->method('close');

        $result = KafkaUtil::retry($client, new HeartbeatRequest(), 3);

        $this->assertSame(ErrorCode::NONE, $result->getErrorCode());
    }

    public function testUnsupportedVersionThrowsWhenNoLowerVersionRemains(): void
    {
        $failed = (new HeartbeatResponse())->setErrorCode(ErrorCode::UNSUPPORTED_VERSION);
        $client = $this->createMock(ClientInterface::class);
        $client->method('sendRecv')->willReturn($failed);
        $client->method('downgradeApiVersion')->willReturn(false);
        $client->expects($this->never())->method('close');

        $this->expectException(KafkaErrorException::class);
        KafkaUtil::retry($client, new HeartbeatRequest(), 3);
    }

    public function testApiVersionStepsDownOneVersionAtATime(): void
    {
        $client = new SyncClient('127.0.0.1', 1, new CommonConfig());
        $key    = new ApiVersionsResponseKey();
        $key->setApiKey(ApiKeys::PROTOCOL_HEARTBEAT);
        $key->setMinVersion(2);
        $key->setMaxVersion(4);
        $client->setApiKeys([$key]);
        $request = new HeartbeatRequest();

        $this->assertSame(4, $client->getRequestApiVersion($request));
        $this->assertTrue($client->downgradeApiVersion(ApiKeys::PROTOCOL_HEARTBEAT));
        $this->assertSame(3, $client->getRequestApiVersion($request));
        $this->assertTrue($client->downgradeApiVersion(ApiKeys::PROTOCOL_HEARTBEAT));
        $this->assertSame(2, $client->getRequestApiVersion($request));
        $this->assertFalse($client->downgradeApiVersion(ApiKeys::PROTOCOL_HEARTBEAT));
        $this->assertSame(2, $client->getRequestApiVersion($request));
    }

    public function testAClosedConnectionIsRetriedOnce(): void
    {
        $config = new CommonConfig();
        $client = new SyncClient('127.0.0.1', 1, $config, ClosedSocket::class);
        try {
            $client->sendRecv(new ApiVersionsRequest());
            $this->fail('a connection that stays closed must not succeed');
        } catch (SocketException $exception) {
            $this->assertSame('closed', $exception->getMessage());
        }
        /** @var ClosedSocket $socket */
        $socket = $client->getSocket();
        $this->assertSame(2, $socket->sends);
        $this->assertSame(1, $socket->connects);
    }

    public function testAShortFrameIsRejected(): void
    {
        $client = new class('127.0.0.1', 1, new CommonConfig(), ShortFrameSocket::class) extends SyncClient {
            public function read(): string
            {
                return $this->readFrame();
            }
        };
        $this->expectException(SocketException::class);
        $client->read();
    }

    public function testFailedReaderCannotCloseTheRetriedConnection(): void
    {
        self::coRun(function (): void {
            $client = new class('localhost', 1, (new CommonConfig())->setRecvTimeout(1), ReconnectSocket::class) extends SwooleClient {
                protected function updateApiVersions(): void
                {
                }
            };
            try {
                $response = $client->sendRecv(new ApiVersionsRequest());
                $this->assertSame(ErrorCode::NONE, $response->getErrorCode());
            } finally {
                $client->close();
            }
        });
    }

    public function testSwooleClientRejectsAShortFrame(): void
    {
        self::coRun(function (): void {
            $config = new CommonConfig();
            $config->setRecvTimeout(2);
            $client = new SwooleClient('127.0.0.1', 1, $config, ShortFrameSocket::class);
            try {
                $client->sendRecv(new ApiVersionsRequest());
                $this->fail('a short frame must not be parsed');
            } catch (SocketException $exception) {
                $this->assertSame('Connection closed', $exception->getMessage());
            }
        });
    }

    public function testSwooleClientReportsASocketErrorOnce(): void
    {
        self::coRun(function (): void {
            $calls  = 0;
            $config = new CommonConfig();
            $config->setRecvTimeout(2);
            $config->setExceptionCallback(static function () use (&$calls): void {
                $calls++;
            });
            $client = new SwooleClient('127.0.0.1', 1, $config, ErrorSocket::class);
            try {
                $client->sendRecv(new ApiVersionsRequest());
                $this->fail('a broken socket must not return a response');
            } catch (\RuntimeException $exception) {
                $this->assertSame('boom', $exception->getMessage());
            }
            Coroutine::sleep(0.05);
            $this->assertSame(1, $calls);
        });
    }

    public function testSwooleClientDoesNotRegisterNoResponseRequests(): void
    {
        self::coRun(function (): void {
            $client = new SwooleClient('127.0.0.1', 1, new CommonConfig(), ShortFrameSocket::class);
            for ($i = 0; $i < 5; $i++) {
                $client->send(new ApiVersionsRequest(), null, false);
            }

            $this->assertSame([0, 0], $this->requestState($client));
            $client->close();
        });
    }

    public function testSwooleClientCleansRequestStateWhenSendFails(): void
    {
        self::coRun(function (): void {
            $client = new SwooleClient('127.0.0.1', 1, new CommonConfig(), SendErrorSocket::class);
            try {
                $client->send(new ApiVersionsRequest());
                $this->fail('a failed write must not return a correlation id');
            } catch (SocketException) {
            }

            $this->assertSame([0, 0], $this->requestState($client));
        });
    }

    public function testSwooleClientCleansAllRequestStateAfterTimeout(): void
    {
        self::coRun(function (): void {
            $config = (new CommonConfig())->setRecvTimeout(0.01);
            $client = new SwooleClient('127.0.0.1', 1, $config, TimeoutSocket::class);
            $id     = $client->send(new ApiVersionsRequest());
            try {
                $client->recv($id);
                $this->fail('a silent socket must time out');
            } catch (\RuntimeException $exception) {
                $this->assertSame('Recv data timeout', $exception->getMessage());
            }

            $this->assertSame([0, 0], $this->requestState($client));
            $this->assertTrue($client->getSocket()->closed);
        });
    }

    public function testSwooleClientCloseDoesNotBlockOnAFullChannel(): void
    {
        self::coRun(function (): void {
            $client  = new SwooleClient('127.0.0.1', 1, new CommonConfig(), ShortFrameSocket::class);
            $channel = new Coroutine\Channel(1);
            $channel->push('buffered-response');
            $channels = new \ReflectionProperty(SwooleClient::class, 'recvChannels');
            $channels->setAccessible(true);
            $channels->setValue($client, [1 => $channel]);

            $client->close();

            // The first buffered result wins; a second terminal notification must not block.
            $this->assertSame('buffered-response', $channel->pop());
            $this->assertSame([0, 0], $this->requestState($client));
        });
    }

    /**
     * @return int[]
     */
    private function requestState(SwooleClient $client): array
    {
        $channels = new \ReflectionProperty(SwooleClient::class, 'recvChannels');
        $channels->setAccessible(true);
        $maps = new \ReflectionProperty(SyncClient::class, 'waitResponseMaps');
        $maps->setAccessible(true);

        return [\count($channels->getValue($client)), \count($maps->getValue($client))];
    }
}

class ClosedSocket implements SocketInterface
{
    public int $sends = 0;

    public int $connects = 0;

    private CommonConfig $config;

    public function __construct(string $host, int $port, ?CommonConfig $config = null)
    {
        $this->config = $config ?? new CommonConfig();
    }

    public function getHost(): string
    {
        return '127.0.0.1';
    }

    public function getPort(): int
    {
        return 1;
    }

    public function getConfig(): CommonConfig
    {
        return $this->config;
    }

    public function isConnected(): bool
    {
        return $this->connects > 0;
    }

    public function connect(): void
    {
        $this->connects++;
    }

    public function close(): bool
    {
        return true;
    }

    public function send(string $data, ?float $timeout = null): int
    {
        $this->sends++;
        throw new SocketException('closed');
    }

    public function recv(int $length, ?float $timeout = null): string
    {
        return '';
    }
}

class ShortFrameSocket implements SocketInterface
{
    private CommonConfig $config;

    public function __construct(string $host, int $port, ?CommonConfig $config = null)
    {
        $this->config = $config ?? new CommonConfig();
    }

    public function getHost(): string
    {
        return '127.0.0.1';
    }

    public function getPort(): int
    {
        return 1;
    }

    public function getConfig(): CommonConfig
    {
        return $this->config;
    }

    public function isConnected(): bool
    {
        return true;
    }

    public function connect(): void
    {
    }

    public function close(): bool
    {
        return true;
    }

    public function send(string $data, ?float $timeout = null): int
    {
        return \strlen($data);
    }

    public function recv(int $length, ?float $timeout = null): string
    {
        return 'abc';
    }
}

class SendErrorSocket extends ShortFrameSocket
{
    public function send(string $data, ?float $timeout = null): int
    {
        throw new SocketException('write failed');
    }
}

class TimeoutSocket extends ShortFrameSocket
{
    public bool $closed = false;

    public function isConnected(): bool
    {
        return !$this->closed;
    }

    public function close(): bool
    {
        $this->closed = true;

        return true;
    }

    public function recv(int $length, ?float $timeout = null): string
    {
        Coroutine::sleep(10);

        return '';
    }
}

class ErrorSocket implements SocketInterface
{
    private CommonConfig $config;

    public function __construct(string $host, int $port, ?CommonConfig $config = null)
    {
        $this->config = $config ?? new CommonConfig();
    }

    public function getHost(): string
    {
        return '127.0.0.1';
    }

    public function getPort(): int
    {
        return 1;
    }

    public function getConfig(): CommonConfig
    {
        return $this->config;
    }

    public function isConnected(): bool
    {
        return true;
    }

    public function connect(): void
    {
    }

    public function close(): bool
    {
        return true;
    }

    public function send(string $data, ?float $timeout = null): int
    {
        return \strlen($data);
    }

    public function recv(int $length, ?float $timeout = null): string
    {
        throw new \RuntimeException('boom');
    }
}

class ReconnectSocket extends TimeoutSocket
{
    private int $reads = 0;

    public function connect(): void
    {
        $this->closed = false;
    }

    public function recv(int $length, ?float $timeout = null): string
    {
        // Let the caller start waiting before the reader reports the disconnect.
        Coroutine::sleep(0.005);
        if (++$this->reads === 1) {
            $this->close();
            throw new SocketException('First connection closed');
        }
        if ($this->closed) {
            throw new SocketException('New connection closed before retry response');
        }

        // ApiVersions v1, correlation id 2, no API keys and zero throttle time.
        return match ($this->reads) {
            2       => pack('N', 14),
            3       => pack('NnNN', 2, 0, 0, 0),
            default => throw new SocketException('End of input'),
        };
    }
}
