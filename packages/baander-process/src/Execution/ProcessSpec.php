<?php

declare(strict_types=1);

namespace Baander\Process\Execution;

final readonly class ProcessSpec
{
    /**
     * @param non-empty-list<string> $argv
     * @param array<string, string> $environment
     * @param array<int, resource> $descriptors open files for the process besides the standard streams, by descriptor number
     */
    public function __construct(
        public array $argv,
        public ?string $cwd = null,
        public array $environment = [],
        public ?float $timeout = null,
        public ?string $stdin = null,
        public ?string $logPath = null,
        public bool $passthrough = false,
        public bool $processGroup = false,
        public bool $ignoreCancellation = false,
        public bool $appendLog = false,
        public ?string $stderrLogPath = null,
        public float $terminationGrace = 0.25,
        public bool $replaceEnvironment = false,
        public ?ProcessWatch $watch = null,
        public array $descriptors = [],
    ) {
        if (array_any($descriptors, static fn(mixed $file, int $descriptor): bool => $descriptor <= 4)) {
            throw new \InvalidArgumentException('Descriptors up to 4 belong to the standard streams and the process-group launcher.');
        }
        if (!is_finite($terminationGrace) || $terminationGrace < 0) {
            throw new \InvalidArgumentException('Process termination grace must be finite nonnegative seconds.');
        }
    }

    /** @param array<string,string> $environment */
    public function withExecution(array $environment, ?string $cwd, ?float $timeout, bool $ignoreCancellation): self
    {
        return clone($this, [
            'environment' => $environment,
            'cwd' => $cwd,
            'timeout' => $timeout,
            'ignoreCancellation' => $ignoreCancellation,
        ]);
    }

    /** @param non-empty-list<string> $arguments */
    public function withArguments(array $arguments): self
    {
        return clone($this, ['argv' => $arguments]);
    }
}
