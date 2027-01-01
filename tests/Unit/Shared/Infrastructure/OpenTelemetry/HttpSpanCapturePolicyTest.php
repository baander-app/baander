<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Infrastructure\OpenTelemetry;

use App\Shared\Application\Port\SystemSettingsPortInterface;
use App\Shared\Infrastructure\OpenTelemetry\HttpSpanCapturePolicy;
use App\Tests\Fixtures\Swoole\CoroutineProbe;
use Fiber;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class HttpSpanCapturePolicyTest extends TestCase
{
    public function testChangesAreReadAtTheRefreshBoundary(): void
    {
        $now = 10.0;
        $settings = $this->createMock(SystemSettingsPortInterface::class);
        $settings->expects(self::exactly(3))->method('get')->with('diagnostics.spans_enabled')->willReturn(true, false, true);
        $policy = new HttpSpanCapturePolicy($settings, static function () use (&$now): float {
            return $now;
        });

        self::assertTrue($policy->enabled());
        $now = 14.999;
        self::assertTrue($policy->enabled());
        $now = 15.0;
        self::assertFalse($policy->enabled());
        $now = 19.999;
        self::assertFalse($policy->enabled());
        $now = 20.0;
        self::assertTrue($policy->enabled());
    }

    public function testLookupFailureDisablesCaptureAndThrottlesRetry(): void
    {
        $now = 0.0;
        $reads = 0;
        $settings = $this->createMock(SystemSettingsPortInterface::class);
        $settings->expects(self::exactly(3))->method('get')->willReturnCallback(static function () use (&$reads): bool {
            if (++$reads === 2) {
                throw new RuntimeException('Store unavailable');
            }

            return true;
        });
        $policy = new HttpSpanCapturePolicy($settings, static function () use (&$now): float {
            return $now;
        });

        self::assertTrue($policy->enabled());
        $now = 5.0;
        self::assertFalse($policy->enabled());
        $now = 9.999;
        self::assertFalse($policy->enabled());
        $now = 10.0;
        self::assertTrue($policy->enabled());
    }

    public function testARequestDuringALookupGetsTheLastDecisionAndStartsNoSecondLookup(): void
    {
        $now = 0.0;
        $answers = [true, false];
        $settings = $this->createMock(SystemSettingsPortInterface::class);
        $settings->expects(self::exactly(2))->method('get')->willReturnCallback(static function () use (&$answers): bool {
            Fiber::suspend();

            return array_shift($answers);
        });
        $policy = new HttpSpanCapturePolicy($settings, static function () use (&$now): float {
            return $now;
        });
        $lookup = new Fiber($policy->enabled(...));
        $lookup->start();
        self::assertFalse($policy->enabled(), 'Nothing was decided yet.');
        $lookup->resume();
        self::assertTrue($policy->enabled());

        $now = 5.0;
        $lookup = new Fiber($policy->enabled(...));
        $lookup->start();
        self::assertTrue($policy->enabled());
        $now = 11.0;
        self::assertTrue($policy->enabled());
        $lookup->resume();
        self::assertFalse($policy->enabled());
        // A slow lookup still gives the worker a quiet interval from its end.
        $now = 15.999;
        self::assertFalse($policy->enabled());
    }

    public function testARequestInACoroutineDoesNotWaitForItsOwnLookup(): void
    {
        $probe = CoroutineProbe::create([dirname(__DIR__, 4) . '/Fixtures/Swoole/span-policy-lookup.php']);
        $probe->setTimeout(10);
        $probe->run();

        self::assertTrue($probe->isSuccessful(), $probe->getOutput() . $probe->getErrorOutput());
        self::assertSame(
            ['atOnce' => [false, true], 'afterTheLookup' => true],
            json_decode($probe->getOutput(), true, flags: JSON_THROW_ON_ERROR),
        );
    }
}
