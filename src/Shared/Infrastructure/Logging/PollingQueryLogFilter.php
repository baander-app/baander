<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Logging;

use Monolog\Handler\Handler;
use Monolog\Level;
use Monolog\LogRecord;
use Swoole\Coroutine;

/**
 * Takes the statements of a background poll out of a development kernel's logs, which hold
 * every statement at debug level. It has to be the first handler: a record it takes reaches
 * no other one. The mark is per coroutine, so the statements of a request that runs at the
 * same time stay in the log.
 */
final class PollingQueryLogFilter extends Handler
{
    private const string MARK = self::class;

    /**
     * @template T
     *
     * @param \Closure(): T $poll
     *
     * @return T
     */
    public static function run(\Closure $poll): mixed
    {
        $context = Coroutine::getContext();
        if ($context === null || isset($context[self::MARK])) {
            return $poll();
        }
        $context[self::MARK] = true;
        try {
            return $poll();
        } finally {
            unset($context[self::MARK]);
        }
    }

    public function isHandling(LogRecord $record): bool
    {
        return $record->level === Level::Debug
            && $record->channel === 'doctrine'
            && isset(Coroutine::getContext()[self::MARK]);
    }

    public function handle(LogRecord $record): bool
    {
        return $this->isHandling($record);
    }
}
