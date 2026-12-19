<?php
/**
 * This file is part of Swoole.
 *
 * @link     https://www.swoole.com
 * @contact  team@swoole.com
 * @license  https://github.com/swoole/library/blob/master/LICENSE
 */

declare(strict_types=1);

namespace Swoole\Kafka\Client;

use Swoole\Coroutine;
use Swoole\Coroutine\Channel;
use Swoole\Kafka\Config\CommonConfig;
use Swoole\Kafka\Exception\SocketException;
use Swoole\Kafka\Protocol\AbstractRequest;
use Swoole\Kafka\Protocol\AbstractResponse;
use Swoole\Kafka\Protocol\ApiKeys;
use Swoole\Kafka\Protocol\KafkaRequest;
use Swoole\Kafka\Protocol\RequestHeader\RequestHeader;
use Swoole\Kafka\Protocol\ResponseHeader\ResponseHeader;
use Swoole\Kafka\Protocol\Type\Int32;
use Swoole\Kafka\Socket\SwooleSocket;
use Swoole\Kafka\Trace;

class SwooleClient extends SyncClient
{
    /**
     * @var bool
     */
    protected $coRecvRunning = false;

    /**
     * @var \Swoole\Coroutine\Channel[]
     */
    protected $recvChannels = [];

    /**
     * @var int|bool
     */
    private $recvCoId = false;

    /**
     * @var bool
     */
    private $closing = false;

    /**
     * @var int
     */
    private $readerGeneration = 0;

    public function __construct(string $host, int $port, ?CommonConfig $config = null, string $socketClass = SwooleSocket::class)
    {
        parent::__construct($host, $port, $config, $socketClass);
    }

    public function __destruct()
    {
        try {
            $this->close();
        } catch (\Throwable) {
            // Destructors must not hide the exception that abandoned the client.
        }
    }

    public function connect(): void
    {
        if ($this->coRecvRunning || $this->socket->isConnected()) {
            $this->close();
        }
        $this->closing = false;
        try {
            parent::connect();
        } catch (\Throwable $e) {
            $this->close();
            throw $e;
        }
    }

    public function close(): bool
    {
        $cid                   = $this->recvCoId;
        $this->closing         = true;
        $this->coRecvRunning   = false;
        $this->recvCoId        = false;
        $this->readerGeneration++;
        $channels               = $this->recvChannels;
        $this->recvChannels     = [];
        $this->waitResponseMaps = [];

        $inCoroutine = Coroutine::getCid() >= 0;
        $cancel      = $inCoroutine && \is_int($cid) && $cid !== Coroutine::getCid() && Coroutine::exists($cid);
        if ($cancel) {
            Coroutine::cancel($cid);
        }

        try {
            $result = $this->socket->close();
        } finally {
            if ($cancel) {
                // The old reader must finish before a waiter can reconnect this socket.
                Coroutine::join([$cid]);
            }
            self::notifyChannels($channels, new SocketException('Connection closed'));
        }

        return $result;
    }

    /**
     * Send message to kafka server.
     *
     * If successful, return the correlationId
     */
    public function send(AbstractRequest $request, ?RequestHeader $header = null, bool $hasResponse = true): int
    {
        if ($this->closing || !$this->socket->isConnected()) {
            throw new SocketException('Connection closed');
        }

        $apiKey = $request->getRequestApiKey();
        if ($header === null) {
            $header = new RequestHeader();
            $header->setRequestApiKey($apiKey);
            $header->setRequestApiVersion($this->getRequestApiVersion($request));
            $header->setClientId($this->getConfig()->getClientId());
            $header->setCorrelationId(++$this->correlationIdIncrValue);
        }
        $kafkaRequest  = new KafkaRequest($request, $header);
        $correlationId = $header->getCorrelationId();
        Trace::log(sprintf('send %s correlation=%d %s:%d', $request->getApiKeyText(), $correlationId, $this->getHost(), $this->getPort()));

        if ($hasResponse) {
            // Register before writing: a fast broker response may arrive before recv() starts.
            $this->recvChannels[$correlationId]     = new Channel(1);
            $this->waitResponseMaps[$correlationId] = [
                'apiKey'           => $apiKey,
                'apiVersion'       => $header->getRequestApiVersion(),
                'flexibleVersions' => $request->getFlexibleVersions(),
            ];
        }

        try {
            $this->socket->send($kafkaRequest->pack());
        } catch (\Throwable $e) {
            unset($this->recvChannels[$correlationId], $this->waitResponseMaps[$correlationId]);
            throw $e;
        }

        return $correlationId;
    }

    public function recv(?int $correlationId, ?ResponseHeader &$header = null): AbstractResponse
    {
        if (!isset($this->waitResponseMaps[$correlationId], $this->recvChannels[$correlationId])) {
            throw new \InvalidArgumentException(sprintf('Invalid correlationId %s', $correlationId));
        }
        $mapData = $this->waitResponseMaps[$correlationId];
        $channel = $this->recvChannels[$correlationId];

        try {
            if (!$this->coRecvRunning) {
                $this->startRecvCo();
            }
            $timeout = $this->getConfig()->getRecvTimeout();
            Trace::log(sprintf('recv pop correlation=%s timeout=%s %s:%d', $correlationId, $timeout, $this->getHost(), $this->getPort()));
            $data = $channel->pop($timeout);
            Trace::log(sprintf('recv pop done correlation=%s %s', $correlationId, $data === false ? 'timeout' : ($data instanceof \Throwable ? $data::class : 'frame')));
            if ($data === false) {
                // A late response for this correlation id would corrupt the next request on the
                // same connection, so a request timeout closes the whole transport.
                $this->close();
                throw new \RuntimeException('Recv data timeout');
            }
            if ($data instanceof \Throwable) {
                throw $data;
            }

            $header = new ResponseHeader();
            $header->unpack($data, $size, ResponseHeader::parseVersion($mapData['apiVersion'], $mapData['flexibleVersions'], $mapData['apiKey']));
            $data = substr($data, $size);

            return ApiKeys::createResponse($mapData['apiKey'], $data, $mapData['apiVersion']);
        } finally {
            // Timeouts, exceptions and response parser failures must not leak request state.
            unset($this->recvChannels[$correlationId], $this->waitResponseMaps[$correlationId]);
        }
    }

    private function startRecvCo(): void
    {
        if ($this->closing || !$this->socket->isConnected()) {
            throw new SocketException('Connection closed');
        }

        $this->coRecvRunning = true;
        $generation          = ++$this->readerGeneration;
        $socket              = $this->socket;
        $self                = \WeakReference::create($this);
        Trace::log(sprintf('recv co create %s:%d', $this->getHost(), $this->getPort()));
        $cid = Coroutine::create(static function () use ($self, $socket, $generation): void {
            $failure = null;
            try {
                while (true) {
                    $client = $self->get();
                    if (!$client instanceof self || !$client->readerIsCurrent($generation)) {
                        break;
                    }
                    unset($client);

                    // Do not hold a strong client reference across a blocking read. Otherwise a
                    // forgotten client can never be destructed and Coroutine\run() never returns.
                    $data   = $socket->recv(4, -1);
                    $client = $self->get();
                    if (!$client instanceof self || !$client->readerIsCurrent($generation)) {
                        break;
                    }
                    if (\strlen($data) !== 4) {
                        $failure = new SocketException('Connection closed');
                        break;
                    }
                    $length = Int32::unpack($data);
                    if ($length < 0 || $length > $client->getConfig()->getMaxFrameLength()) {
                        $failure = new SocketException(sprintf('Invalid response length %d', $length));
                        break;
                    }

                    unset($client);
                    $data   = $socket->recv($length, -1);
                    $client = $self->get();
                    if (!$client instanceof self || !$client->readerIsCurrent($generation)) {
                        break;
                    }
                    if (\strlen($data) !== $length) {
                        $failure = new SocketException('Connection closed');
                        break;
                    }

                    $correlationId = Int32::unpack($data);
                    if (isset($client->recvChannels[$correlationId])) {
                        $channel = $client->recvChannels[$correlationId];
                        // A duplicate response must not block the only reader on a full channel.
                        if (!$channel->isFull()) {
                            $channel->push($data);
                        }
                    }
                }
            } catch (\Throwable $e) {
                $failure = $e;
            }

            $client = $self->get();
            if ($client instanceof self) {
                $client->finishReader($generation, $failure);
            }
        });
        // create() can run the reader to completion before returning its id.
        if ($this->readerIsCurrent($generation)) {
            if ($cid === false) {
                $this->finishReader($generation, new SocketException('Could not start response reader'));
            } else {
                $this->recvCoId = $cid;
            }
        }
    }

    private function readerIsCurrent(int $generation): bool
    {
        return !$this->closing && $this->coRecvRunning && $this->readerGeneration === $generation;
    }

    private function finishReader(int $generation, ?\Throwable $failure): void
    {
        if ($this->readerGeneration !== $generation) {
            return;
        }

        $this->closing          = true;
        $this->coRecvRunning    = false;
        $this->recvCoId         = false;
        $channels               = $this->recvChannels;
        $this->recvChannels     = [];
        $this->waitResponseMaps = [];
        $failure                = $failure ?? new SocketException('Connection closed');
        Trace::log(sprintf('recv co exit %s:%d %s: %s', $this->getHost(), $this->getPort(), $failure::class, $failure->getMessage()));

        // Both the callback and a woken waiter can reconnect the same socket wrapper.
        // Close only the current generation and finish cleanup before yielding to either.
        try {
            $this->socket->close();
        } catch (\Throwable) {
            // Preserve the original failure for every waiter.
        }

        try {
            $callback = $this->getConfig()->getExceptionCallback();
            if ($callback) {
                $callback($failure);
            }
        } catch (\Throwable $callbackError) {
            Trace::log(sprintf('recv co exception callback failed %s: %s', $callbackError::class, $callbackError->getMessage()));
        }
        self::notifyChannels($channels, $failure);
    }

    /**
     * @param Channel[] $channels
     */
    private static function notifyChannels(array $channels, \Throwable $error): void
    {
        if (Coroutine::getCid() < 0) {
            return;
        }
        foreach ($channels as $channel) {
            try {
                // Channel::push(..., 0) waits indefinitely on Swoole 6.3. There is no yield
                // between isFull() and this push, so an available slot is safe to use.
                if (!$channel->isFull()) {
                    $channel->push($error);
                }
            } catch (\Throwable) {
                // Closing a client is best effort and must not deadlock or throw from a reader.
            }
        }
    }
}
