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

/** @internal A statement never leaves the worker that owns its connection. */
final class RemotePDOResult
{
    private array $columns = [];

    public function __construct(private readonly \PDOStatement $statement)
    {
    }

    public function invoke(string $method, array $args): mixed
    {
        switch ($method) {
            case 'execute':
                return $this->execute(...$args);
            case 'bindColumn':
                [$column, $type, $length, $options] = $args;
                return $this->statement->bindColumn($column, $this->columns[$column], $type, $length, $options);
            case 'fetch':
            case 'fetchAll':
            case 'fetchColumn':
                $rows    = $this->statement->{$method}(...$args);
                $objects = [];
                $this->pack($rows, $objects);
                foreach ($this->columns as $column) {
                    if (is_resource($column) || is_object($column)) {
                        throw new \PDOException('RemotePDO cannot transfer a live bound column');
                    }
                }
                return [$rows, $this->columns, $objects];
            case 'debugDumpParams':
                ob_start();
                try {
                    return [$this->statement->debugDumpParams(), ob_get_contents()];
                } finally {
                    ob_end_clean();
                }
        }
        if (!in_array($method, [
            'closeCursor', 'columnCount', 'errorCode', 'errorInfo', 'getAttribute', 'getColumnMeta',
            'nextRowset', 'rowCount', 'setAttribute', 'setFetchMode', 'bindValue',
        ], true)) {
            throw new \PDOException("Unsupported PDOStatement method {$method}");
        }
        return $this->statement->{$method}(...$args);
    }

    private function execute(?array $params, array $bindings): array
    {
        $values = [];
        foreach ($bindings as $key => [$name, $value, $type, $length, $options]) {
            $values[$key] = $value;
            if (!$this->statement->bindParam($name, $values[$key], $type, $length, $options)) {
                return [false, []];
            }
        }
        $ok = $this->statement->execute($params);
        foreach ($values as $value) {
            if (is_resource($value)) {
                throw new \PDOException('RemotePDO cannot transfer a live output stream');
            }
        }
        return [$ok, $values];
    }

    // RemoteObject would otherwise marshal stdClass rows as live remote handles.
    private function pack(mixed &$value, array &$objects, array $path = []): void
    {
        if ($value instanceof \stdClass) {
            $objects[] = $path;
            $value     = (array) $value;
        } elseif (is_object($value) || is_resource($value)) {
            throw new \PDOException('RemotePDO supports scalar, array and stdClass results only');
        }
        if (is_array($value)) {
            foreach ($value as $key => &$item) {
                if (!is_scalar($item) && $item !== null) {
                    $this->pack($item, $objects, [...$path, $key]);
                }
            }
        }
    }
}
