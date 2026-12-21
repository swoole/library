<?php
/**
 * This file is part of Swoole.
 *
 * @link     https://www.swoole.com
 * @contact  team@swoole.com
 * @license  https://github.com/swoole/library/blob/master/LICENSE
 */

declare(strict_types=1);

namespace Swoole\Database;

/** @internal Owns one native PDO connection in the RemoteObject worker. */
final class RemotePDOConnection
{
    private readonly \PDO $pdo;

    public function __construct(string $dsn, ?string $username, #[\SensitiveParameter] ?string $password, array $options)
    {
        self::validate($dsn, $options);
        $this->pdo = new \PDO($dsn, $username, $password, $options);
    }

    public static function validate(string $dsn, array $options): void
    {
        if (!in_array(strstr($dsn, ':', true), ['odbc', 'oci', 'firebird'], true)) {
            throw new \PDOException('RemotePDO only supports odbc, oci and firebird DSNs');
        }
        if (!empty($options[\PDO::ATTR_PERSISTENT]) || isset($options[\PDO::ATTR_STATEMENT_CLASS])) {
            throw new \PDOException('RemotePDO does not support persistent connections or custom statement classes');
        }
    }

    public function invoke(string $method, array $args): mixed
    {
        if (!in_array($method, [
            'beginTransaction', 'commit', 'rollBack', 'inTransaction', 'exec', 'prepare', 'query',
            'errorInfo', 'errorCode', 'getAttribute', 'setAttribute', 'lastInsertId', 'quote',
        ], true)) {
            throw new \PDOException("Unsupported PDO method {$method}");
        }
        if ($method === 'setAttribute' && in_array($args[0], [\PDO::ATTR_PERSISTENT, \PDO::ATTR_STATEMENT_CLASS], true)) {
            throw new \PDOException('Unsupported RemotePDO attribute');
        }
        $result = $this->pdo->{$method}(...$args);
        return $result instanceof \PDOStatement ? new RemotePDOResult($result) : $result;
    }
}
