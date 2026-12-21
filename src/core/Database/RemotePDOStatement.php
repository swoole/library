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

if (!class_exists(\PDOStatement::class, false)) {
    return;
}

final class RemotePDOStatement extends \PDOStatement
{
    private array $bindings = [];

    private array $columns = [];

    public function __construct(private readonly RemoteObject $statement, string $query)
    {
        $this->queryString = $query;
    }

    public function bindParam(string|int $param, mixed &$var, int $type = \PDO::PARAM_STR, int $maxLength = 0, mixed $driverOptions = null): bool
    {
        if (($type & ~\PDO::PARAM_INPUT_OUTPUT) === \PDO::PARAM_LOB && $var === null) {
            throw new \PDOException('RemotePDO does not support output LOB streams');
        }
        // Pass current values at execute time. References themselves cannot cross the socket.
        $this->bindings[self::key($param)] = [$param, &$var, $type, $maxLength, $driverOptions];
        return true;
    }

    public function bindValue(string|int $param, mixed $value, int $type = \PDO::PARAM_STR): bool
    {
        unset($this->bindings[self::key($param)]);
        return RemotePDO::invoke($this->statement, __FUNCTION__, [$param, $value, $type]);
    }

    public function execute(?array $params = null): bool
    {
        if ($params !== null) {
            $this->bindings = [];
        }
        [$success, $outputs] = RemotePDO::invoke($this->statement, __FUNCTION__, [$params, $this->bindings]);
        foreach ($outputs as $key => $value) {
            $this->bindings[$key][1] = $value;
        }
        return $success;
    }

    public function getIterator(): \Iterator
    {
        while (($row = $this->fetch()) !== false) {
            yield $row;
        }
    }

    public function bindColumn(string|int $column, mixed &$var, int $type = \PDO::PARAM_STR, int $maxLength = 0, mixed $driverOptions = null): bool
    {
        if (!RemotePDO::invoke($this->statement, __FUNCTION__, [$column, $type, $maxLength, $driverOptions])) {
            return false;
        }
        $this->columns[$column] = &$var;
        return true;
    }

    public function fetchObject(?string $class = 'stdClass', array $constructorArgs = []): object|false
    {
        if ($class !== 'stdClass' || $constructorArgs !== []) {
            throw new \PDOException('RemotePDO supports fetchObject() with stdClass only');
        }
        $row = $this->fetch(\PDO::FETCH_ASSOC);
        return $row === false ? false : (object) $row;
    }

    public function debugDumpParams(): ?bool
    {
        [$result, $dump] = RemotePDO::invoke($this->statement, __FUNCTION__, []);
        echo $dump;
        return $result;
    }

    public function closeCursor(): bool
    {
        return RemotePDO::invoke($this->statement, __FUNCTION__, func_get_args());
    }

    public function columnCount(): int
    {
        return RemotePDO::invoke($this->statement, __FUNCTION__, func_get_args());
    }

    public function errorCode(): ?string
    {
        return RemotePDO::invoke($this->statement, __FUNCTION__, func_get_args());
    }

    public function errorInfo(): array
    {
        return RemotePDO::invoke($this->statement, __FUNCTION__, func_get_args());
    }

    public function fetch(int $mode = \PDO::FETCH_DEFAULT, int $cursorOrientation = \PDO::FETCH_ORI_NEXT, int $cursorOffset = 0): mixed
    {
        [$value, $columns, $objects] = RemotePDO::invoke($this->statement, __FUNCTION__, func_get_args());
        return $this->unpack($value, $columns, $objects);
    }

    public function fetchAll(int $mode = \PDO::FETCH_DEFAULT, mixed ...$args): array
    {
        [$value, $columns, $objects] = RemotePDO::invoke($this->statement, __FUNCTION__, func_get_args());
        return $this->unpack($value, $columns, $objects);
    }

    public function fetchColumn(int $column = 0): mixed
    {
        [$value, $columns, $objects] = RemotePDO::invoke($this->statement, __FUNCTION__, func_get_args());
        return $this->unpack($value, $columns, $objects);
    }

    public function getAttribute(int $name): mixed
    {
        return RemotePDO::invoke($this->statement, __FUNCTION__, func_get_args());
    }

    public function getColumnMeta(int $column): array|false
    {
        return RemotePDO::invoke($this->statement, __FUNCTION__, func_get_args());
    }

    public function nextRowset(): bool
    {
        return RemotePDO::invoke($this->statement, __FUNCTION__, func_get_args());
    }

    public function rowCount(): int
    {
        return RemotePDO::invoke($this->statement, __FUNCTION__, func_get_args());
    }

    public function setAttribute(int $attribute, mixed $value): bool
    {
        return RemotePDO::invoke($this->statement, __FUNCTION__, func_get_args());
    }

    public function setFetchMode(int $mode, mixed ...$args): true
    {
        return RemotePDO::invoke($this->statement, __FUNCTION__, func_get_args());
    }

    private static function key(string|int $param): string|int
    {
        return is_int($param) ? $param : ':' . ltrim($param, ':');
    }

    private function unpack(mixed $value, array $columns, array $objects): mixed
    {
        foreach ($columns as $column => $data) {
            $this->columns[$column] = $data;
        }
        foreach ($objects as $path) {
            $row = &$value;
            foreach ($path as $key) {
                $row = &$row[$key];
            }
            $row = (object) $row;
            unset($row);
        }
        return $value;
    }
}
