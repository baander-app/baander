<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Doctrine\Platform;

use App\Shared\Infrastructure\Swoole\Async;
use Closure;
use Swoole\Coroutine;

/**
 * Whether the coroutine at hand, which in the web server is one request, has committed a change. A later fault then
 * decides nothing about its own transaction, but sending the request again would repeat the change.
 * CommitNotingConnection notes it. Outside a coroutine nothing is noted.
 */
final class CommittedWork
{
    private const string BOOKKEEPING = self::class . '.bookkeeping';

    public static function note(): void
    {
        if (Async::inCoroutine() && !isset(Coroutine::getContext()[self::BOOKKEEPING])) {
            Coroutine::getContext()[self::class] = true;
        }
    }

    /**
     * Runs a write that is no change of the request's and is as good when it happens twice, such as the time at which
     * a key was last used. What it commits by itself is not noted.
     *
     * @param Closure(): mixed $write
     */
    public static function bookkeeping(Closure $write): void
    {
        if (!Async::inCoroutine()) {
            $write();

            return;
        }
        $context = Coroutine::getContext();
        $context[self::BOOKKEEPING] = true;
        try {
            $write();
        } finally {
            unset($context[self::BOOKKEEPING]);
        }
    }

    public static function exists(): bool
    {
        return Async::inCoroutine() && isset(Coroutine::getContext()[self::class]);
    }
}
