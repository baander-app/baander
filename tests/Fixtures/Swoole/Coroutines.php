<?php

declare(strict_types=1);

namespace App\Tests\Fixtures\Swoole;

use App\Shared\Infrastructure\Swoole\BackgroundWork;
use SwooleBundle\SwooleBundle\Bridge\Swoole\Swoole;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Container\CoWrapper;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Container\ServicePool\ServicePoolContainer;

/** What starts coroutines in a web worker, without services that are pooled. */
final class Coroutines
{
    public static function background(): BackgroundWork
    {
        return new BackgroundWork(new CoWrapper(new ServicePoolContainer([]), new Swoole()));
    }
}
