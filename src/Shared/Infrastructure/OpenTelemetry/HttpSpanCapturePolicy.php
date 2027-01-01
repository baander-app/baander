<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\OpenTelemetry;

use App\Shared\Application\Port\SystemSettingsPortInterface;
use App\Shared\Application\Settings\DiagnosticsSettingDefinitions;
use App\Shared\Infrastructure\Swoole\Async;
use Closure;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Container\CoWrapper;
use Throwable;

final class HttpSpanCapturePolicy
{
    private const float REFRESH_SECONDS = 5.0;

    private readonly Closure $clock;
    private float $refreshAt = 0.0;
    private bool $refreshing = false;
    private bool $enabled = false;

    /** @param (Closure(): float)|null $clock */
    public function __construct(
        private readonly SystemSettingsPortInterface $settings,
        ?Closure $clock = null,
        private readonly ?CoWrapper $coWrapper = null,
    ) {
        $this->clock = $clock ?? static fn (): float => hrtime(true) / 1e9;
    }

    /** The last decision. Every request asks, `/live` included, so none waits for the lookup of a new one. */
    public function enabled(): bool
    {
        if (!$this->refreshing && ($this->clock)() >= $this->refreshAt) {
            $this->refreshing = true;
            try {
                if ($this->coWrapper !== null && Async::inCoroutine()) {
                    $this->coWrapper->go($this->refresh(...));
                } else {
                    $this->refresh();
                }
            } catch (Throwable) {
                // The worker has no coroutine left; a later request tries again.
                $this->refreshing = false;
            }
        }

        return $this->enabled;
    }

    private function refresh(): void
    {
        try {
            $this->enabled = $this->settings->get(DiagnosticsSettingDefinitions::SPANS_ENABLED) === true;
        } catch (Throwable) {
            $this->enabled = false;
        } finally {
            $this->refreshAt = ($this->clock)() + self::REFRESH_SECONDS;
            $this->refreshing = false;
        }
    }
}
