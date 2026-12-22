<?php
/**
 * This file is part of Swoole.
 *
 * @link     https://www.swoole.com
 * @contact  team@swoole.com
 * @license  https://github.com/swoole/library/blob/master/LICENSE
 */

declare(strict_types=1);

namespace Swoole\MongoDB;

use Swoole\ConnectionPool;
use Swoole\Coroutine;
use Swoole\RemoteObject;
use Swoole\RemoteObject\Client as Transport;

/**
 * A bounded pool of independent MongoDB clients on the default RemoteObject server.
 * Create one pool per worker and share it between coroutines.
 */
final class ClientPool
{
    private readonly ConnectionPool $pool;

    /** @var array<int, Client> */
    private array $active = [];

    public function __construct(int $size, ?string $uri = Client::DEFAULT_URI, array $uriOptions = [], array $driverOptions = [])
    {
        if (swoole_library_get_option('mongodb_remote_object_client') !== null) {
            throw new \InvalidArgumentException('MongoDB pooling requires independent RemoteObject connections');
        }
        // Reserve capacity without yielding. Establish the connection only after checkout.
        $this->pool = new ConnectionPool(static fn () => new ClientSlot($uri, $uriOptions, $driverOptions), $size);
    }

    /**
     * Nested calls in the same coroutine share the current loan. Consume cursors and end sessions
     * and transactions inside the callback. Do not pass remote handles to another coroutine or
     * keep them after the callback returns.
     *
     * @template T
     * @param callable(Client): T $callback
     * @param float $timeout seconds to wait for a free client, nonpositive for no time limit
     * @return T
     */
    public function withClient(callable $callback, float $timeout = -1): mixed
    {
        $cid = Coroutine::getCid();
        if (isset($this->active[$cid])) {
            return $callback($this->active[$cid]);
        }

        return $this->pool->withConnection(function (ClientSlot $slot) use ($cid, $callback) {
            $client             = $slot->get();
            $this->active[$cid] = $client;
            $completed          = false;
            try {
                $result = $callback($client);
                if ($result === $client || $result instanceof RemoteObject || $result instanceof \Generator) {
                    throw new \LogicException('Consume MongoDB handles inside the pool callback');
                }
                $completed = true;
                return $result;
            } finally {
                unset($this->active[$cid]);
                // A failed operation can leave a transaction or a response in an unknown state.
                if (!$completed || Coroutine::isCanceled()) {
                    $slot->reset();
                }
            }
        }, $timeout);
    }

    public function close(): void
    {
        $this->pool->close();
    }
}

/** @internal Each client owns its transport and selection cache for the lifetime of one socket. */
final class ClientSlot
{
    private ?Client $client = null;

    private ?Transport $transport = null;

    private ?\WeakReference $socket = null;

    public function __construct(private ?string $uri, private array $uriOptions, private array $driverOptions)
    {
    }

    public function get(): Client
    {
        $socket = $this->socket?->get();
        if ($this->client !== null && $socket !== null && $socket === $this->transport?->connectionToken()?->get()) {
            return $this->client;
        }

        $transport       = swoole_get_default_remote_object_client();
        $this->client    = new Client($this->uri, $this->uriOptions, $this->driverOptions, $transport);
        $this->transport = $transport;
        $this->socket    = $transport->connectionToken();
        return $this->client;
    }

    public function reset(): void
    {
        $this->client    = null;
        $this->transport = null;
        $this->socket    = null;
    }
}
