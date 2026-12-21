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
use MongoDB\Model\BSONArray;
use MongoDB\Model\BSONDocument;
use Swoole\RemoteObject\Client;
use Swoole\RemoteObject\Exception;

/** @internal The client owns at most one batch and decodes only the current document. */
final class CursorBuffer
{
    private array $rows = [];

    private mixed $current = null;

    private array $typeMap = CursorBatch::TYPE_MAP;

    private string $start = 'rewind';

    private bool $eof = false;

    private ?array $error = null;

    private bool $reading = false;

    private bool $failed = false;

    public static function supported(): bool
    {
        return class_exists(Document::class, false) && class_exists(BSONDocument::class) && class_exists(BSONArray::class);
    }

    public function started(): bool
    {
        return $this->reading || $this->failed || $this->start !== 'rewind';
    }

    public function setTypeMap(array $typemap): void
    {
        // Once prefetch has started, the worker returns raw BSON regardless of the local type map.
        $raw           = current($this->rows);
        $doc           = $raw === false ? Document::fromPHP([]) : Document::fromBSON($raw);
        $value         = $doc->toPHP($typemap);
        $this->current = $raw === false ? null : $value;
        $this->typeMap = $typemap;
    }

    public function iterate(string $method, Client $client, int $id): mixed
    {
        if ($this->reading) {
            throw new Exception('The MongoDB cursor is being read by another coroutine');
        }
        if ($this->failed && ($method === 'next' || $method === 'rewind')) {
            throw new Exception('Cannot continue a failed MongoDB cursor read');
        }
        switch ($method) {
            case 'current':
                if (key($this->rows) === null) {
                    return null;
                }
                return $this->current ??= Document::fromBSON(current($this->rows))->toPHP($this->typeMap);
            case 'key':
                return key($this->rows);
            case 'valid':
                return key($this->rows) !== null;
            case 'rewind':
                if ($this->started()) {
                    if (key($this->rows) === 0) {
                        return null;
                    }
                    // The driver decides whether the cursor is still rewindable. Keep our position on error.
                    $client->execute('/iterate', ['object' => $id, 'method' => 'rewind']);
                    return null;
                }
                break;
            case 'next':
                if ($this->eof && key($this->rows) === null) {
                    // Advancing an already exhausted cursor raises a driver exception.
                    $client->execute('/iterate', ['object' => $id, 'method' => 'next']);
                    return null;
                }
                $this->current = null;
                if (next($this->rows) !== false) {
                    return null;
                }
                $this->rows = [];
                if ($this->error !== null) {
                    throw Exception::fromResponse(['exception' => $this->error]);
                }
                if ($this->eof) {
                    return null;
                }
                break;
        }

        $this->reading = true;
        try {
            $reply = $client->execute('/iterate', [
                'object' => $id,
                'method' => 'bsonBatch',
                'start'  => $this->start,
            ]);
        } catch (\Throwable $e) {
            // Cancellation or loss of the reply leaves the worker's position unknown. Never replay it.
            $this->failed = true;
            throw $e;
        } finally {
            $this->reading = false;
        }
        $this->rows  = $reply['rows'];
        $this->start = !empty($reply['pending']) ? 'current' : 'next';
        $this->eof   = $reply['eof'] ?? false;
        $this->error = $reply['exception'] ?? null;
        return null;
    }
}
