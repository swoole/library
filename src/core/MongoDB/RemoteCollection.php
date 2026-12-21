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

use MongoDB\BSON\Document;
use MongoDB\Collection;
use MongoDB\Driver\Cursor;
use Swoole\RemoteObject;
use Swoole\RemoteObject\Adapter;
use Swoole\RemoteObject\Client;
use Swoole\RemoteObject\Context;
use Swoole\RemoteObject\Exception;

/** @internal Negotiate raw BSON before executing a collection operation, including writes. */
final class RemoteCollection extends Adapter
{
    private const OPTIONS = [
        'find'              => 1,
        'aggregate'         => 1,
        'findone'           => 1,
        'findoneanddelete'  => 1,
        'findoneandreplace' => 2,
        'findoneandupdate'  => 2,
    ];

    public static function init(): void
    {
        self::register(Collection::class, array_keys(self::OPTIONS), Cursor::class, 'bsonBatch');
    }

    public static function encode(array &$request): void
    {
        if (CursorBuffer::supported()) {
            $request['acceptBson'] = 1;
        }
    }

    public static function invoke(object $object, string $method, array $args, Context $context): array
    {
        $accept = isset($context->request->post['acceptBson']);
        $map    = self::prepare($object, $method, $args, $accept);
        $result = $object->{$method}(...$args);
        if ($map !== null && $result instanceof Document) {
            return ['result' => (string) $result, 'mongodbTypeMap' => $map];
        }
        $reply = ['result' => $result];
        if ($map !== null && $result instanceof Cursor) {
            $reply['mongodbCursor'] = true;
            if ($accept && $map !== CursorBatch::TYPE_MAP) {
                $reply['mongodbTypeMap'] = $map;
            }
        }
        return $reply;
    }

    public static function iterate(object $iterator, Context $context): array
    {
        return CursorBatch::read($iterator, $context->getParam('start'), !empty($context->request->post['all']));
    }

    public static function supportsTypeMap(array $map): bool
    {
        if ($map === CursorBatch::TYPE_MAP) {
            return true;
        }
        foreach ($map as $key => $value) {
            if (!isset(CursorBatch::TYPE_MAP[$key]) || !in_array($value, ['array', 'object'], true)) {
                return false;
            }
        }
        return true;
    }

    /** Return the mapping to send with the response, or null to keep the original call. */
    public static function prepare(Collection $collection, string $method, array &$args, bool $negotiated): ?array
    {
        $method = strtolower($method);
        if (!isset(self::OPTIONS[$method]) || !class_exists(Document::class, false)
            || !method_exists($collection, 'getCodec') || $collection->getCodec() !== null) {
            return null;
        }
        $index   = self::OPTIONS[$method];
        $options = $args['options'] ?? $args[$index] ?? [];
        if (!is_array($options) || isset($options['codec'])) {
            return null;
        }
        $map = $options['typeMap'] ?? $collection->getTypeMap();
        if (!is_array($map) || !self::supportsTypeMap($map)) {
            return null;
        }
        if ($method === 'find' || $method === 'aggregate') {
            // Older clients only understand the default type map.
            if (!$negotiated && $map !== CursorBatch::TYPE_MAP) {
                return null;
            }
            return CursorBatch::supports($method, $args, $options) ? $map : null;
        }
        if (!$negotiated) {
            return null;
        }

        // Preserve positional and named arguments, including findOne() without a filter.
        $key = array_key_exists($index, $args) ? $index : 'options';
        if (array_key_exists($key, $args) && !is_array($args[$key])) {
            return null;
        }
        $args[$key]['typeMap'] = ['root' => 'bson'];
        // findAndModify returns its document under "value" in the command response.
        if ($method !== 'findone' && !isset($map['root']) && isset($map['document'])) {
            $map['root'] = $map['document'];
        }
        return $map;
    }

    public static function decode(Client $client, array &$reply): void
    {
        if (!isset($reply['mongodbCursor']) && !isset($reply['mongodbTypeMap'])) {
            return;
        }
        $map = $reply['mongodbTypeMap'] ?? CursorBatch::TYPE_MAP;
        if (!is_array($map) || !self::supportsTypeMap($map)) {
            throw new Exception('Invalid remote MongoDB type map');
        }
        if (isset($reply['mongodbCursor']) && $reply['result'] instanceof RemoteObject) {
            if (CursorBuffer::supported()) {
                $reply['iterator'] = new CursorBuffer($client, $reply['result']->getObjectId(), $map);
            }
        } elseif (is_string($reply['result'])) {
            $reply['result'] = Document::fromBSON($reply['result'])->toPHP($map);
        }
    }
}
