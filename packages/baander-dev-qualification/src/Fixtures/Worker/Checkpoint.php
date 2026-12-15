<?php

declare(strict_types=1);

namespace Baander\DevQualification\Fixtures\Worker;

use Baander\Configuration\Suites\SuiteFile;
use Baander\Containers\Docker\Client;
use Baander\DevQualification\Fixtures\Runtime;
use Baander\Filesystem\AtomicFile;
use Baander\Process\Execution\RunningProcess;

final readonly class Checkpoint
{
    public Runtime $runtime;
    public Client $docker;
    public string $artifacts;
    public string $control;
    public string $execution;
    public string $postgres;
    public string $database;
    public string $web;
    public Measurements $measurements;

    /** @param list<string> $arguments */
    public function __construct(array $arguments, string $root, float $seconds)
    {
        if (count($arguments) !== 6) {
            throw new \InvalidArgumentException('Expected artifacts control execution web postgres database');
        }
        [$this->artifacts, $this->control, $this->execution, $this->web, $this->postgres, $this->database] = $arguments;
        $this->runtime = new Runtime($root, $seconds);
        $this->docker = $this->runtime->docker();
        $this->measurements = new Measurements($this->runtime, $this->docker, $this->artifacts);
        if (!is_dir($this->artifacts)) {
            mkdir($this->artifacts, 0700, true);
        }
    }

    /** @param list<string> $arguments */
    public function capture(array $arguments, string $name, float $timeout = 12, bool $check = true): string
    {
        $result = $this->docker->run($arguments, timeout: $timeout, check: false);
        file_put_contents($this->artifacts . '/' . $name, $result->stdout);
        if ($result->stderr !== '') {
            file_put_contents($this->artifacts . '/' . $name . '.log', $result->stderr);
        }
        Runtime::require(
            !$check || ($result->exitCode === 0 && !$result->timedOut && !$result->cancelled),
            'Checkpoint command failed; see ' . $this->artifacts . '/' . $name,
        );
        return $result->stdout;
    }

    /** @param list<string> $arguments */
    public function background(array $arguments, string $output, string $errors, float $seconds): RunningProcess
    {
        return $this->docker->start(
            $arguments,
            timeout: $seconds,
            logPath: $this->artifacts . '/' . $output,
            stderrLogPath: $this->artifacts . '/' . $errors,
            terminationGrace: 3,
        );
    }

    public function pressureReady(RunningProcess $process): void
    {
        $this->runtime->await(
            function () use ($process): bool {
                Runtime::require($this->runtime->alive($process), 'Pressure fixture exited before it became ready');
                $path = $this->artifacts . '/pressure.log';
                return is_file($path) && str_contains(file_get_contents($path), 'heldAudioIdentities');
            },
            5,
            .05,
            'Pressure fixture did not establish occupied slots',
        );
    }

    public function mediaReady(RunningProcess $client, float $seconds = 30): void
    {
        $this->runtime->await(
            function () use ($client): bool {
                Runtime::require($this->runtime->alive($client), 'Media client exited before it became ready');
                return $this->docker->run(
                    ['exec', $this->web, 'test', '-f', 'storage/two-command/capacity-ready'],
                    check: false,
                )->exitCode === 0;
            },
            $seconds,
            .2,
            'Media client did not become ready',
        );
    }

    public function inspectBefore(): void
    {
        $this->capture(
            [
                'inspect',
                $this->control,
                $this->execution,
                $this->postgres,
                preg_replace(
                    '/-postgres$/D',
                    '-redis',
                    $this->postgres,
                ),
                $this->web,
            ],
            'containers-before.json',
        );
    }

    public function inspectAfter(string $name = 'containers-after.json'): void
    {
        $this->capture(['inspect', $this->control, $this->execution], $name);
    }

    public function copy(string $source, string $name): void
    {
        $this->docker->run(['cp', $source, $this->artifacts . '/' . $name]);
    }

    /**
     * The operator drill as a child process; its exit status reaches the parent drill.
     *
     * @return non-empty-list<string>
     */
    public static function operatorCommand(string $root): array
    {
        return SuiteFile::load()->child('worker-operator-child')->argv($root);
    }

    /** @param array<string,string> $environment */
    public static function operator(
        Runtime $runtime,
        string $artifacts,
        array $environment,
        ?float $seconds = null,
    ): void {
        if (!is_dir(dirname($artifacts))) {
            mkdir(dirname($artifacts), 0700, true);
        }
        $runtime->run(
            self::operatorCommand($runtime->root),
            env: array_replace(self::operatorEnvironment($runtime, $artifacts), $environment, [
                'BAANDER_TEST_ARTIFACTS' => $artifacts,
            ]),
            timeout: $seconds,
            logPath: $artifacts . '.log',
            terminationGrace: 40,
        );
    }

    /** @return array<string,string> */
    public static function operatorEnvironment(Runtime $runtime, string $artifacts): array
    {
        $targetFile = $artifacts . '-target.json';
        AtomicFile::writeJson($targetFile, $runtime->docker()->target->toArray());
        return array_replace($runtime->environment, ['BAANDER_TOOLING_TARGET_FILE' => $targetFile]);
    }

}
