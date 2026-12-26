<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Swoole;

use App\Shared\Infrastructure\Doctrine\Platform\QueryLimits;
use SwooleBundle\SwooleBundle\Server\Runtime\Bootable;

/**
 * Limits the database queries of the web server.
 *
 * Implements Bootable: boot() runs once in the server master, before it forks its workers, and
 * never in a console command or a background worker.
 */
final class WebQueryLimits implements Bootable
{
    public function boot(array $runtimeConfiguration = []): void
    {
        QueryLimits::enable();
    }
}
