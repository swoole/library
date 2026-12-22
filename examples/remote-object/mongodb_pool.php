<?php
/**
 * This file is part of Swoole.
 *
 * @link     https://www.swoole.com
 * @contact  team@swoole.com
 * @license  https://github.com/swoole/library/blob/master/LICENSE
 */

declare(strict_types=1);

use Swoole\Coroutine;
use Swoole\Coroutine\WaitGroup;
use Swoole\MongoDB\ClientPool;

require dirname(__DIR__) . '/bootstrap.php';

Co\run(static function (): void {
    // Share one pool per application worker. Size it for the available RemoteObject workers.
    $pool  = new ClientPool(4, MONGODB_SERVER_URL);
    $group = new WaitGroup();
    foreach (range(1, 16) as $id) {
        $group->add();
        Coroutine::create(static function () use ($pool, $group, $id): void {
            try {
                // The coroutine keeps this connection until it exits, including across yields.
                $client = $pool->get(timeout: 1.0);
                $rows   = $client->test->items->find(['owner' => $id], ['limit' => 10])->toArray();
                printf("Owner %d has %d matching items\n", $id, count($rows));
            } finally {
                $group->done();
            }
        });
    }
    $group->wait();
    $pool->close();
});
