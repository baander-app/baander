<?php

declare(strict_types=1);

namespace Baander\Deployment\Turnkey;

use Baander\Deployment\Preset;
use Baander\Deployment\Presets\Configuration;
use Baander\Deployment\Presets\MediaFolderNotice;
use Baander\Deployment\Presets\MediaFoldersRefused;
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
    private \Closure $execute;

    /**
     * @param array<string,string> $environment
     * @param (\Closure(string, ?string, bool, bool): array<string,mixed>)|null $execute runs a preset action as Preset::execute() does, with its configuration file and its two flags
     */
    public function __construct(
        private readonly string $source,
        private readonly string $stateDirectory,
        private readonly array $environment,
        ?\Closure $output = null,
        ?\Closure $execute = null,
        private readonly float $foldersRetrySeconds = 30.0,
    ) {
        if (!str_starts_with($stateDirectory, '/')) {
            throw new \InvalidArgumentException('Turnkey state directory must be absolute.');
        }
        $this->output = $output ?? static function (string $line): void {
            fwrite(STDOUT, $line . "\n");
        };
        $this->execute = $execute ?? fn(string $action, ?string $configuration, bool $workersRemoved, bool $forReturnedFolders): array
            => Preset::execute($action, $this->stateDirectory, $configuration, $this->source, $this->environment, $workersRemoved, $forReturnedFolders);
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
        return ($this->execute)('pull', $this->configurationFile(), false, false);
    }

    /** @return array<string,mixed> */
    public function start(bool $pull = true, bool $forReturnedFolders = false): array
    {
        $this->configure();
        if ($pull && $this->pullsImages()) {
            $this->pull();
        }

        return ($this->execute)('start', $this->configurationFile(), false, $forReturnedFolders);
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
        return ($this->execute)('stop', null, $workersRemoved, false);
    }

    /** @return array<string,mixed> */
    public function status(): array
    {
        return ($this->execute)('status', null, false, false);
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
                $started = $this->startWithItsFolders($signals);
                if ($started === null) {
                    $this->stopIfSaved();

                    return 0;
                }
                $this->report($started);
                $this->serveWithReturningFolders($signals, $started);
            } catch (\Throwable $error) {
                if ($signals->receivedSignal() === null) {
                    throw $error;
                }
                $this->stopIfSaved();

                return 0;
            }
            $this->report($this->stop());

            return 0;
        } finally {
            $signals->close();
        }
    }

    /**
     * Starts the deployment as soon as its new media folders can be read. Docker would restart a
     * controller that exits after longer and longer waits, and each one would download the images
     * again.
     *
     * @return array<string,mixed>|null null when a signal ended the wait
     */
    private function startWithItsFolders(SignalScope $signals): ?array
    {
        $told = null;
        while (true) {
            try {
                return $this->start(pull: $told === null);
            } catch (MediaFoldersRefused $refusal) {
                if ($refusal->problems !== $told) {
                    $told = $refusal->problems;
                    ($this->output)(MediaFolderNotice::refused($told, $this->removal(...)) . "\nBånder tries again every " . (int) $this->foldersRetrySeconds . ' seconds.');
                }
            }
            if (!$this->pause($signals, $this->foldersRetrySeconds)) {
                return null;
            }
        }
    }

    /**
     * Serves until a signal arrives. A deployment that was started without some of its folders is
     * started once more when one of them can be read: after a restart of the computer, Docker can be
     * up long before a drive or a network share is mounted, and a container that runs never sees a
     * drive that is mounted later. Nothing else restarts it here.
     *
     * @param array<string,mixed> $report the start's
     */
    private function serveWithReturningFolders(SignalScope $signals, array $report): void
    {
        $leftOut = [];
        while (true) {
            $problems = $report['mediaFoldersLeftOut'] ?? [];
            if ($problems !== [] && $problems != $leftOut) {
                ($this->output)(MediaFolderNotice::leftOut($problems, $this->removal(...)) . "\nBånder looks for them every " . (int) $this->foldersRetrySeconds . ' seconds and starts again once one can be read.');
            }
            if (isset($report['mediaFolderWarnings'])) {
                ($this->output)(MediaFolderNotice::warnings($report['mediaFolderWarnings']));
            }
            $leftOut = $problems;
            if (!$this->pause($signals, $leftOut === [] ? INF : $this->foldersRetrySeconds)) {
                return;
            }
            $report = $this->look($leftOut);
            if ($report['returned'] === []) {
                continue;
            }
            try {
                $report = $this->start(pull: false, forReturnedFolders: true);
            } catch (MediaFoldersRefused $refusal) {
                $report = ['mediaFoldersLeftOut' => array_replace($leftOut, $refusal->problems)];
                continue;
            } catch (\Throwable $error) {
                // A start that failed before it stopped anything is tried again; exiting would restart the server.
                if (!$this->healthy()) {
                    throw $error;
                }
                $report = ['mediaFoldersLeftOut' => $leftOut];
                continue;
            }
            $this->report($report);
        }
    }

    /**
     * A look that fails, as while Docker itself restarts, leaves the server alone: it says nothing
     * about the folders.
     *
     * @param array<array-key,string> $leftOut
     * @return array<string,mixed>
     */
    private function look(array $leftOut): array
    {
        try {
            return ($this->execute)(Preset::LOOK, null, false, false);
        } catch (\Throwable) {
            return ['returned' => [], 'mediaFoldersLeftOut' => $leftOut];
        }
    }

    /** False when a signal arrived. */
    private function pause(SignalScope $signals, float $seconds): bool
    {
        $end = hrtime(true) / 1e9 + $seconds;
        while (hrtime(true) / 1e9 < $end) {
            if ($signals->receivedSignal() !== null) {
                return false;
            }
            $signals->dispatch();
        }

        return $signals->receivedSignal() === null;
    }

    private function removal(string $name): string
    {
        if (($this->environment[ConfigurationFile::CONFIG_FILE] ?? '') !== '') {
            return MediaFolderNotice::removalFromConfiguration($name);
        }

        return 'remove ' . $name . '=' . ($this->configure()->mediaFolders[$name] ?? '') . ' from ' . ConfigurationFile::MEDIA_FOLDERS . ' in the file .env, then run docker compose up -d beside it';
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
