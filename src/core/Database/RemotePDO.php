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

use Swoole\RemoteObject;
use Swoole\RemoteObject\Exception;

if (!class_exists(\PDO::class, false)) {
    return;
}

/** The runtime hook binds one proxy and one RemoteObject connection per PDO handle. */
final class RemotePDO extends \PDO
{
    private readonly RemoteObject $connection;

    public function __construct(string $dsn, ?string $username = null, #[\SensitiveParameter] ?string $password = null, ?array $options = null)
    {
        $options ??= [];
        RemotePDOConnection::validate($dsn, $options);
        self::checkValues($options);
        try {
            // Open cursors and uncommitted transactions may hold locks until destruction.
            $client           = swoole_get_default_remote_object_client(['defer_release' => false]);
            $this->connection = $client->create(RemotePDOConnection::class, $dsn, $username, $password, $options);
        } catch (Exception $e) {
            self::rethrow($e);
        }
    }

    public static function connect(string $dsn, ?string $username = null, #[\SensitiveParameter] ?string $password = null, ?array $options = null): static
    {
        return new self($dsn, $username, $password, $options);
    }

    /** @internal Shared with RemotePDOStatement. Never replay an ambiguous database operation. */
    public static function invoke(RemoteObject $object, string $method, array $args): mixed
    {
        try {
            self::checkValues($args);
            return $object->invoke($method, $args);
        } catch (Exception $e) {
            self::rethrow($e);
        }
    }

    public function prepare(string $query, array $options = []): \PDOStatement|false
    {
        $stmt = self::invoke($this->connection, __FUNCTION__, [$query, $options]);
        return $stmt === false ? false : new RemotePDOStatement($stmt, $query);
    }

    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): \PDOStatement|false
    {
        $stmt = self::invoke($this->connection, __FUNCTION__, func_get_args());
        return $stmt === false ? false : new RemotePDOStatement($stmt, $query);
    }

    public function beginTransaction(): bool
    {
        return self::invoke($this->connection, __FUNCTION__, func_get_args());
    }

    public function commit(): bool
    {
        return self::invoke($this->connection, __FUNCTION__, func_get_args());
    }

    public function rollBack(): bool
    {
        return self::invoke($this->connection, __FUNCTION__, func_get_args());
    }

    public function inTransaction(): bool
    {
        return self::invoke($this->connection, __FUNCTION__, func_get_args());
    }

    public function errorCode(): ?string
    {
        return self::invoke($this->connection, __FUNCTION__, func_get_args());
    }

    public function errorInfo(): array
    {
        return self::invoke($this->connection, __FUNCTION__, func_get_args());
    }

    public function exec(string $statement): int|false
    {
        return self::invoke($this->connection, __FUNCTION__, func_get_args());
    }

    public function getAttribute(int $attribute): mixed
    {
        return self::invoke($this->connection, __FUNCTION__, func_get_args());
    }

    public function lastInsertId(?string $name = null): string|false
    {
        return self::invoke($this->connection, __FUNCTION__, func_get_args());
    }

    public function quote(string $string, int $type = \PDO::PARAM_STR): string|false
    {
        return self::invoke($this->connection, __FUNCTION__, func_get_args());
    }

    public function setAttribute(int $attribute, mixed $value): bool
    {
        return self::invoke($this->connection, __FUNCTION__, func_get_args());
    }

    // serialize() would silently turn a stream resource into integer zero.
    private static function checkValues(array $args, int $depth = 0): void
    {
        foreach ($args as $value) {
            if (is_resource($value) || is_object($value) || $depth > 32) {
                throw new \PDOException('RemotePDO parameters must contain only scalar values, null and arrays');
            }
            if (is_array($value)) {
                self::checkValues($value, $depth + 1);
            }
        }
    }

    private static function rethrow(Exception $e): never
    {
        $exception            = new \PDOException(preg_replace('/^Server Error: /', '', $e->getMessage()), 0, $e);
        $exception->errorInfo = $e->getRemoteErrorInfo();
        // PDO uses string SQLSTATEs, while the base Exception constructor accepts integers only.
        (new \ReflectionProperty(\PDOException::class, 'code'))->setValue($exception, $e->getRemoteCode() ?? $e->getCode());
        throw $exception;
    }
}
