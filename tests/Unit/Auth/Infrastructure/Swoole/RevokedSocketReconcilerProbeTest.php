<?php

declare(strict_types=1);

namespace App\Tests\Unit\Auth\Infrastructure\Swoole;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * Runs the reconciler's real Swoole timer in a child process: every tick queries the
 * database in a coroutine the swoole bundle does not manage, so the tick must give back
 * the pooled services that coroutine took.
 */
final class RevokedSocketReconcilerProbeTest extends TestCase
{
    public function testEachTickReleasesThePooledServicesItsCoroutineTook(): void
    {
        self::assertTrue(extension_loaded('swoole'), 'The reconciler timer requires Swoole.');
        $process = new Process([PHP_BINARY, dirname(__DIR__, 5) . '/tests/Fixtures/Auth/revoked-socket-reconciler-ticks.php']);
        $process->setTimeout(8);

        $process->run();

        self::assertTrue($process->isSuccessful(), $process->getErrorOutput() . $process->getOutput());
        self::assertSame("two ticks, each released its coroutine, each closed the dead token\n", $process->getOutput());
    }
}
