<?php
/**
 * This file is part of Swoole.
 *
 * @link     https://www.swoole.com
 * @contact  team@swoole.com
 * @license  https://github.com/swoole/library/blob/master/LICENSE
 */

declare(strict_types=1);

namespace Swoole\RemoteObject;

/** @internal Adapters are registered locally. Never resolve a class name supplied by the peer. */
abstract class Adapter
{
    private static array $targets = [];

    private static array $methods = [];

    private static array $iterators = [];

    /** @return class-string<self>|null */
    public static function forObject(mixed $object): ?string
    {
        return is_object($object) ? (self::$targets[$object::class] ?? null) : null;
    }

    /** @return class-string<self>|null */
    public static function forMethod(string $method): ?string
    {
        return self::$methods[strtolower($method)] ?? null;
    }

    /** @return class-string<self>|null */
    public static function forIterator(mixed $iterator, string $method): ?string
    {
        return is_object($iterator) ? (self::$iterators[$iterator::class][$method] ?? null) : null;
    }

    abstract public static function encode(array &$request): void;

    abstract public static function decode(Client $client, array &$reply): void;

    abstract public static function invoke(object $object, string $method, array $args, Context $context): array;

    abstract public static function iterate(object $iterator, Context $context): array;

    protected static function register(string $target, array $methods, string $iterator, string $operation): void
    {
        self::$targets[$target] = static::class;
        foreach ($methods as $method) {
            self::$methods[strtolower($method)] = static::class;
        }
        self::$iterators[$iterator][$operation] = static::class;
    }
}
