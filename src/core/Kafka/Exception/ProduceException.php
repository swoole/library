<?php
/**
 * This file is part of Swoole.
 *
 * @link     https://www.swoole.com
 * @contact  team@swoole.com
 * @license  https://github.com/swoole/library/blob/master/LICENSE
 */

declare(strict_types=1);

namespace Swoole\Kafka\Exception;

/**
 * The Produce transport failed after an unknown amount of the request was delivered.
 * The broker may have appended the batch, so blindly replaying it can create duplicates.
 */
class ProduceException extends \RuntimeException
{
}
