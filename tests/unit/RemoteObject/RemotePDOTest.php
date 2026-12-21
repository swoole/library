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

use Swoole\Database\RemotePDO;
use Swoole\Database\RemotePDOConnection;
use Swoole\Database\RemotePDOResult;
use Swoole\RemoteObject\Client;
use Swoole\Tests\TestCase;

/**
 * @internal
 * @covers \Swoole\Database\RemotePDO
 * @covers \Swoole\Database\RemotePDOConnection
 * @covers \Swoole\Database\RemotePDOResult
 * @covers \Swoole\RemoteObject\Client
 */
final class RemotePDOTest extends TestCase
{
    public function testDriverScope(): void
    {
        foreach (['odbc:test', 'oci:dbname=test', 'firebird:dbname=test'] as $dsn) {
            RemotePDOConnection::validate($dsn, []);
        }
        $this->expectException(\PDOException::class);
        new RemotePDO('sqlite::memory:');
    }

    public function testReleasePolicy(): void
    {
        self::coRun(function () {
            foreach ([true, false] as $defer) {
                $client = swoole_get_default_remote_object_client($defer ? [] : ['defer_release' => false]);
                $object = $client->create(\ArrayObject::class, [1, 2]);
                $id     = $object->getObjectId();
                unset($object);
                $queue = (new \ReflectionProperty(Client::class, 'releaseQueue'))->getValue($client);
                $this->assertSame($defer, isset($queue[$id]));
                $this->assertTrue($client->ping());
            }
        });
    }

    public function testStatementBindings(): void
    {
        if (!in_array('sqlite', \PDO::getAvailableDrivers(), true)) {
            self::markTestSkipped('Requires native pdo_sqlite as an in-process statement fixture');
        }
        $db     = new \PDO('sqlite::memory:');
        $result = new RemotePDOResult($db->prepare('SELECT ? AS n'));
        $this->assertSame([true, [1 => 42]], $result->invoke('execute', [null, [1 => [1, 42, \PDO::PARAM_INT, 0, null]]]));
        $this->assertSame([['n' => 42], [], [[]]], $result->invoke('fetch', [\PDO::FETCH_OBJ]));
        $result->invoke('execute', [[12], []]);
        $this->assertTrue($result->invoke('bindColumn', [1, \PDO::PARAM_INT, 0, null]));
        $this->assertSame([true, [1 => 12], []], $result->invoke('fetch', [\PDO::FETCH_BOUND]));
    }
}
