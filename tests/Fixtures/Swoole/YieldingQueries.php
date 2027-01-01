<?php

declare(strict_types=1);

namespace App\Tests\Fixtures\Swoole;

use App\Shared\Infrastructure\Swoole\HookFlags;
use Swoole\Runtime;
use Symfony\Component\Process\Process;

/**
 * Lets the queries of a probe's process give way to its other coroutines while they wait for PostgreSQL, so that
 * requests overlap at each of their statements.
 */
final class YieldingQueries
{
    private const string VARIABLE = 'BAANDER_TEST_QUERIES_YIELD';

    public static function demandOf(Process $probe): void
    {
        $probe->setEnv([...$probe->getEnv(), self::VARIABLE => '1']);
    }

    /** From here on the process may query PostgreSQL in coroutines only. */
    public static function startIfDemanded(): void
    {
        if (getenv(self::VARIABLE) === '1') {
            Runtime::setHookFlags(HookFlags::webServer() | SWOOLE_HOOK_PDO_PGSQL);
        }
    }
}
