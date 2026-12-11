<?php
/**
 * This file is part of Swoole.
 *
 * @link     https://www.swoole.com
 * @contact  team@swoole.com
 * @license  https://github.com/swoole/library/blob/master/LICENSE
 */

declare(strict_types=1);

namespace Swoole\Kafka\Socket;

use Swoole\Kafka\Config\CommonConfig;
use Swoole\Kafka\Exception\ConnectionException;
use Swoole\Kafka\Exception\SocketException;
use Swoole\Kafka\Trace;

class StreamSocket implements SocketInterface
{
    /**
     * read socket max length 5MB.
     *
     * @var int
     */
    public const READ_MAX_LENGTH = 5242880;

    /**
     * max write socket buffer.
     *
     * @var int
     */
    public const MAX_WRITE_BUFFER = 2048;

    /**
     * @var string
     */
    protected $host;

    /**
     * @var int
     */
    protected $port;

    /**
     * @var \Swoole\Kafka\Config\CommonConfig|null
     */
    protected $config;

    /**
     * @var resource|null
     */
    protected $socket;

    public function __construct(string $host, int $port, ?CommonConfig $config = null)
    {
        $this->host = $host;
        $this->port = $port;
        if ($config === null) {
            $config = new CommonConfig();
        }
        $this->config = $config;
    }

    public function getHost(): string
    {
        return $this->host;
    }

    public function getPort(): int
    {
        return $this->port;
    }

    public function getConfig(): CommonConfig
    {
        return $this->config;
    }

    public function isConnected(): bool
    {
        return $this->socket !== null;
    }

    public function connect(): void
    {
        $uri     = $this->getURI();
        $timeout = $this->config->getConnectTimeout();
        if ($timeout < 0) {
            $timeout = null;
        }
        Trace::log(sprintf('socket connect %s timeout=%s', $uri, $timeout === null ? '-1' : $timeout));
        $socket = stream_socket_client(
            $uri,
            $errno,
            $errstr,
            $timeout,
            \STREAM_CLIENT_CONNECT,
            $this->getContext()
        );

        if (!\is_resource($socket)) {
            throw new ConnectionException(sprintf('Could not connect to %s (%s [%d])', $uri, $errstr, $errno));
        }
        $this->socket = $socket;
    }

    public function close(): bool
    {
        if (\is_resource($this->socket)) {
            fclose($this->socket);
            $this->socket = null;

            return true;
        }
        return false;
    }

    public function send(string $data, ?float $timeout = null): int
    {
        $failedAttempts = 0;
        $bytesWritten   = 0;
        $bytesToWrite   = \strlen($data);
        $beginTime      = microtime(true);

        if ($timeout === null) {
            $timeout = $this->config->getSendTimeout();
        }
        while ($bytesWritten < $bytesToWrite) {
            $leftTime = $this->getRemainingTimeout($timeout, $beginTime);
            if ($leftTime >= 0 && $leftTime <= 0) {
                $this->close();
                throw new SocketException('Timed out writing ' . $bytesToWrite . ' bytes to stream after writing ' . $bytesWritten . ' bytes');
            }

            // Both waiting and writing share one total deadline across all partial writes.
            $writable = $this->select([$this->socket], $leftTime, false);
            if ($writable === false || $writable === 0) {
                $this->close();
                throw new SocketException('Timed out writing ' . $bytesToWrite . ' bytes to stream after writing ' . $bytesWritten . ' bytes');
            }

            $wrote = fwrite($this->socket, substr($data, $bytesWritten, self::MAX_WRITE_BUFFER));
            if ($wrote === false) {
                $this->close();
                throw new SocketException('Could not write ' . $bytesToWrite . ' bytes to stream, completed writing only ' . $bytesWritten . ' bytes');
            }

            if ($wrote === 0) {
                $failedAttempts++;
                if ($failedAttempts > $this->config->getMaxWriteAttempts()) {
                    $this->close();
                    throw new SocketException('After ' . $failedAttempts . ' attempts could not write ' . $bytesToWrite . ' bytes to stream, completed writing only ' . $bytesWritten . ' bytes');
                }
            } else {
                $failedAttempts = 0;
            }

            $bytesWritten += $wrote;
        }

        return $bytesWritten;
    }

    public function recv(int $length, ?float $timeout = null): string
    {
        $maxFrameLength = $this->config->getMaxFrameLength();
        if ($length > $maxFrameLength) {
            throw new SocketException(sprintf('Invalid length %d given, it should be lesser than or equals to %d', $length, $maxFrameLength));
        }
        if ($length === 0) {
            return '';
        }
        if ($timeout === null) {
            $timeout = $this->config->getRecvTimeout();
        }
        Trace::log(sprintf('socket recv %s len=%d timeout=%s', $this->getURI(), $length, $timeout));

        $beginTime      = microtime(true);
        $remainingBytes = $length;
        $data           = '';
        while ($remainingBytes > 0) {
            $leftTime = $this->getRemainingTimeout($timeout, $beginTime);
            if ($leftTime >= 0 && $leftTime <= 0) {
                $this->close();
                throw new SocketException(sprintf('Timed out while reading %d bytes from stream, %d bytes are still needed', $length, $remainingBytes));
            }

            // A blocking fread() must always be preceded by select(), including after a short
            // read; otherwise a trickling peer can keep the operation alive past its deadline.
            $readable = $this->select([$this->socket], $leftTime);
            if ($readable === false || $readable === 0) {
                $this->close();
                throw new SocketException(sprintf('Timed out while reading %d bytes from stream, %d bytes are still needed', $length, $remainingBytes));
            }

            $chunk = fread($this->socket, $remainingBytes);
            if ($chunk === false || $chunk === '') {
                if (feof($this->socket)) {
                    $this->close();
                    throw new SocketException(sprintf('Unexpected EOF while reading %d bytes from stream (no data)', $length));
                }
                continue;
            }

            $data .= $chunk;
            $remainingBytes -= \strlen($chunk);
        }

        return $data;
    }

    /**
     * @return int|false
     */
    protected function select(array $sockets, float $timeout, bool $isRead = true)
    {
        $null = [];
        if ($timeout < 0) {
            $seconds = $microSeconds = null;
        } else {
            // Preserve the fractional part: stream_select() expects seconds and microseconds.
            $seconds      = (int) $timeout;
            $microSeconds = (int) (($timeout - $seconds) * 1000000);
        }

        if ($isRead) {
            return stream_select($sockets, $null, $null, $seconds, $microSeconds);
        }

        return stream_select($null, $sockets, $null, $seconds, $microSeconds);
    }

    /**
     * @return resource
     */
    protected function getContext()
    {
        return stream_context_create([
            'ssl' => $this->config->getSsl()->getStreamConfig($this->getHost()),
        ]);
    }

    protected function getURI(): string
    {
        $protocol = 'tcp';
        $ssl      = $this->getConfig()->getSsl();
        if ($ssl->getOpen()) {
            $protocol = 'ssl';
        }

        $host = str_contains($this->host, ':') && !str_starts_with($this->host, '[') ? "[{$this->host}]" : $this->host;

        return sprintf('%s://%s:%s', $protocol, $host, $this->port);
    }

    private function getRemainingTimeout(float $timeout, float $beginTime): float
    {
        return $timeout < 0 ? -1 : $timeout - (microtime(true) - $beginTime);
    }
}
