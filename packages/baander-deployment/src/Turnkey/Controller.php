<?php

declare(strict_types=1);

namespace Baander\Deployment\Turnkey;

use Baander\Deployment\Preset;
use Baander\Deployment\Presets\Configuration;
use Baander\Deployment\Presets\StateStore;
use Baander\Process\Execution\SignalScope;

/**
 * Runs the deployment preset from a container with the Docker socket. Each preset action opens
 * its own executor and state lock, so a stop after SIGTERM starts cleanly even when the signal
 * interrupted the executor that was starting the deployment.
 */
final class Controller
{
    private \Closure $output;

    /** @param array<string,string> $environment */
    public function __construct(
        private readonly string $source,
        private readonly string $stateDirectory,
        private readonly array $environment,
        ?\Closure $output = null,
    ) {
        if (!str_starts_with($stateDirectory, '/')) {
            throw new \InvalidArgumentException('Turnkey state directory must be absolute.');
        }
        $this->output = $output ?? static function (string $line): void {
            fwrite(STDOUT, $line . "\n");
        };
    }

    public function configurationFile(): string
    {
        $configured = $this->environment[ConfigurationFile::CONFIG_FILE] ?? null;
        if ($configured === null || $configured === '') {
            return $this->stateDirectory . '/preset.json';
        }
        if (!str_starts_with($configured, '/')) {
            throw new \InvalidArgumentException('Turnkey preset configuration path must be absolute.');
        }

        return $configured;
    }

    public function configure(): Configuration
    {
        return (new ConfigurationFile($this->configurationFile(), $this->environment))->load();
    }

    /** @return array<string,mixed> */
    public function pull(): array
    {
        return Preset::execute('pull', $this->stateDirectory, $this->configurationFile(), $this->source, $this->environment);
    }

    /** @return array<string,mixed> */
    public function start(): array
    {
        $this->configure();
        if ($this->pullsImages()) {
            $this->pull();
        }

        return Preset::execute('start', $this->stateDirectory, $this->configurationFile(), $this->source, $this->environment);
    }

    private function pullsImages(): bool
    {
        $value = strtolower(trim($this->environment[ConfigurationFile::PULL_IMAGES] ?? 'true'));

        return match ($value) {
            '', '1', 'true', 'yes', 'on' => true,
            '0', 'false', 'no', 'off' => false,
            default => throw new \InvalidArgumentException(ConfigurationFile::PULL_IMAGES . ' must be true or false.'),
        };
    }

    /**
     * @param bool $workersRemoved the operator states that the worker containers were removed outside Baander
     * @return array<string,mixed>
     */
    public function stop(bool $workersRemoved = false): array
    {
        return Preset::execute('stop', $this->stateDirectory, null, $this->source, $this->environment, $workersRemoved);
    }

    /** @return array<string,mixed> */
    public function status(): array
    {
        return Preset::execute('status', $this->stateDirectory, null, $this->source, $this->environment);
    }

    public function healthy(): bool
    {
        try {
            $status = $this->status();

            return ($status['phase'] ?? null) === 'running' && ($status['workersRunning'] ?? null) === true;
        } catch (\Throwable) {
            return false;
        }
    }

    public function serve(): int
    {
        $signals = new SignalScope();
        try {
            try {
                $this->report($this->start());
            } catch (\Throwable $error) {
                if ($signals->receivedSignal() === null) {
                    throw $error;
                }
                $this->stopIfSaved();

                return 0;
            }
            while ($signals->receivedSignal() === null) {
                $signals->dispatch();
            }
            $this->report($this->stop());

            return 0;
        } finally {
            $signals->close();
        }
    }

    private function hasSavedDeployment(): bool
    {
        try {
            return (new StateStore($this->stateDirectory))->load() !== null;
        } catch (\Throwable) {
            return false;
        }
    }

    private function stopIfSaved(): void
    {
        if (!$this->hasSavedDeployment()) {
            return;
        }
        try {
            $this->report($this->stop());
        } catch (\Throwable) {
            // The container is already stopping; the saved state remains for recovery.
        }
    }

    /** @param array<string,mixed> $report */
    public function report(array $report): void
    {
        ($this->output)(json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }
}
