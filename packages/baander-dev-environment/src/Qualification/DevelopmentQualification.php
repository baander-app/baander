<?php

declare(strict_types=1);

namespace Baander\DevEnvironment\Qualification;

use Baander\Configuration\ToolingConfiguration;
use Baander\Containers\Docker\TargetResolver;
use Baander\Filesystem\AtomicFile;
use Baander\Process\Execution\CommandExecutor;
use Baander\Process\Execution\CompletionPolicy;
use Baander\Process\Execution\ProcessSpec;
use Closure;
use InvalidArgumentException;
use RuntimeException;

/**
 * Qualifies the development environment on disposable resources: database safety, then worker
 * source admission, then, unless `--components-only` is given, the integrated acceptance of the
 * real controller. The Docker target is resolved once and every part receives it through
 * BAANDER_TOOLING_TARGET_FILE. A part that returns a non-zero status or throws ends the chain, and
 * so does SIGINT or SIGTERM arriving while a part runs: a part that still returns 0 ends the chain
 * with 128 plus the signal.
 */
final readonly class DevelopmentQualification
{
    public const string COMPONENTS_ONLY = '--components-only';

    /**
     * @param array<string,string> $environment
     * @param Closure(array<string,string>):int $database runs the database drill with these variables added
     * @param Closure(array<string,string>):int $workerSource runs the worker source drill with these variables added
     * @param Closure():?int $interrupted the SIGINT or SIGTERM that arrived since the chain started, or null
     */
    public function __construct(
        private string $root,
        private array $environment,
        private ToolingConfiguration $configuration,
        private CommandExecutor $executor,
        private Closure $database,
        private Closure $workerSource,
        private Closure $interrupted,
    ) {}

    /** @param list<string> $arguments empty, or `--components-only` */
    public function run(array $arguments): int
    {
        $option = $arguments[0] ?? '';
        if (count($arguments) > 1 || !in_array($option, ['', self::COMPONENTS_ONLY], true)) {
            throw new InvalidArgumentException('Unknown option: ' . $option, 2);
        }
        $componentsOnly = $option === self::COMPONENTS_ONLY;
        foreach (['BAANDER_TEST_IMAGE', 'BAANDER_TEST_POSTGRES_IMAGE'] as $variable) {
            $this->required($variable, $variable . ': Select an already built disposable qualification image.');
        }
        $acceptance = [];
        if (!$componentsOnly) {
            foreach (['workspace' => 'BAANDER_QUALIFICATION_WORKSPACE', 'state-root' => 'BAANDER_QUALIFICATION_STATE_ROOT'] as $name => $variable) {
                $acceptance = [...$acceptance, '--' . $name, $this->required($variable, $variable . ': Select a new disposable qualification path.')];
            }
        }
        $shared = ['BAANDER_TOOLING_TARGET_FILE' => $this->target()];
        $status = $this->part($this->database, [...$shared, 'BAANDER_DATABASE_TEST_IMAGE' => $this->environment['BAANDER_TEST_POSTGRES_IMAGE']]);
        if ($status !== 0) {
            return $status;
        }
        $status = $this->part($this->workerSource, $shared);
        if ($status !== 0) {
            return $status;
        }
        if ($componentsOnly) {
            echo "PASS: component safety and source admission. Integrated host acceptance was not selected.\n";
            return 0;
        }
        foreach ([
            'host-state-root' => 'BAANDER_QUALIFICATION_HOST_STATE_ROOT',
            'prepare-shared-paths' => 'BAANDER_QUALIFICATION_PREPARE_SHARED_PATHS',
            'browser-check' => 'BAANDER_QUALIFICATION_BROWSER_CHECK',
        ] as $name => $variable) {
            if (($this->environment[$variable] ?? '') !== '') {
                $acceptance = [...$acceptance, '--' . $name, $this->environment[$variable]];
            }
        }
        $this->executor->run(new ProcessSpec(
            [PHP_BINARY, 'scripts/dev_environment_acceptance.php', ...$acceptance],
            cwd: $this->root,
            environment: $shared,
            timeout: null,
            passthrough: true,
            processGroup: true,
        ), new CompletionPolicy([0]));
        echo "PASS: component safety, source admission and integrated disposable workflow acceptance.\n";
        return 0;
    }

    /**
     * @param Closure(array<string,string>):int $part
     * @param array<string,string> $variables
     */
    private function part(Closure $part, array $variables): int
    {
        $status = $part($variables);
        $signal = $status === 0 ? ($this->interrupted)() : null;
        return $signal === null ? $status : 128 + $signal;
    }

    private function required(string $variable, string $message): string
    {
        $value = $this->environment[$variable] ?? '';
        if ($value === '') {
            throw new RuntimeException($message);
        }
        return $value;
    }

    /** Resolves the Docker target once and returns the file every part reads it from. */
    private function target(): string
    {
        $artifacts = sys_get_temp_dir() . '/baander-development-check-' . bin2hex(random_bytes(8));
        if (!mkdir($artifacts, 0700)) {
            throw new RuntimeException('Cannot create disposable directory.');
        }
        $target = new TargetResolver($this->executor, $this->environment)->resolve($this->configuration->docker, $artifacts . '/transport');
        AtomicFile::writeJson($artifacts . '/target.json', $target->toArray());
        return $artifacts . '/target.json';
    }
}
