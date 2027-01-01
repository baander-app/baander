<?php

declare(strict_types=1);

/*
 * Child process of HttpSpanCapturePolicyTest: a request in a coroutine asks for the span decision while the
 * settings take 0.2 seconds to answer. Prints as JSON the answer it got at once with whether it came before the
 * lookup ended, and the answer after the lookup.
 */

use App\Shared\Application\Port\SystemSettingsPortInterface;
use App\Shared\Infrastructure\OpenTelemetry\HttpSpanCapturePolicy;
use Swoole\Coroutine;
use SwooleBundle\SwooleBundle\Bridge\Swoole\Swoole;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Container\CoWrapper;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Container\ServicePool\ServicePoolContainer;

require dirname(__DIR__, 3) . '/vendor/autoload.php';

final class SlowSpanSettings implements SystemSettingsPortInterface
{
    public bool $hasAnswered = false;

    public function get(string $key): bool
    {
        Coroutine::sleep(0.2);

        return $this->hasAnswered = true;
    }
}

Coroutine\run(static function (): void {
    $settings = new SlowSpanSettings();
    $policy = new HttpSpanCapturePolicy($settings, coWrapper: new CoWrapper(new ServicePoolContainer([]), new Swoole()));
    $atOnce = [$policy->enabled(), !$settings->hasAnswered];
    Coroutine::sleep(0.4);
    echo json_encode(['atOnce' => $atOnce, 'afterTheLookup' => $policy->enabled()], JSON_THROW_ON_ERROR);
});
