<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Infrastructure\Swoole;

use App\Shared\Infrastructure\Swoole\Async;
use App\Shared\Infrastructure\Swoole\CoroutineCanceledException;
use App\Shared\Infrastructure\Swoole\Drain\InFlightStreamAborter;
use App\Tests\Fixtures\Swoole\Coroutines;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Swoole\Coroutine;
use SwooleBundle\SwooleBundle\Bridge\Symfony\HttpFoundation\InFlightStreams;

final class BackgroundWorkTest extends TestCase
{
    public function testTheWorkThatIsLeftWhenAWorkerEndsIsCancelled(): void
    {
        $idle = [];
        $isCancelled = false;
        Coroutine\run(static function () use (&$idle, &$isCancelled): void {
            $background = Coroutines::background();
            $background->run(static function () use (&$isCancelled): void {
                try {
                    Async::sleep(60);
                } catch (CoroutineCanceledException) {
                    $isCancelled = true;
                }
            });
            $idle[] = $background->isIdle();
            new InFlightStreamAborter(new InFlightStreams(static fn (int $fd): bool => true), $background)->abortAll();
            Coroutine::sleep(0.01);
            $idle[] = $background->isIdle();
        });

        self::assertTrue($isCancelled);
        self::assertSame([false, true], $idle);
    }

    public function testWorkThatFailsEndsNothingElse(): void
    {
        $log = (string) tempnam(sys_get_temp_dir(), 'baander-background-');
        $previous = ini_set('error_log', $log);
        $isIdle = false;
        try {
            Coroutine\run(static function () use (&$isIdle): void {
                $background = Coroutines::background();
                $background->run(static fn (): never => throw new RuntimeException('ghita@baander.app'));
                $isIdle = $background->isIdle();
            });
            self::assertTrue($isIdle);
            self::assertStringContainsString('[BackgroundWork] Work after a request failed: RuntimeException', (string) file_get_contents($log));
            self::assertStringNotContainsString('ghita', (string) file_get_contents($log));
        } finally {
            ini_set('error_log', (string) $previous);
            unlink($log);
        }
    }
}
