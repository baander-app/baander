<?php

declare(strict_types=1);

namespace Baander\DevCi\Suites;

use Baander\Configuration\ToolingConfiguration;
use Baander\Process\Execution\CommandFailure;
use Baander\Process\Execution\CompletionPolicy;
use Baander\Process\Execution\EngineExecutor;
use Baander\Process\Execution\ExecutionContext;
use Baander\Process\Execution\ProcessSpec;
use Baander\Process\Execution\SignalScope;
use Closure;
use InvalidArgumentException;
use Throwable;

/**
 * `scripts/test.php`: lists the catalog and calls composed entries in this process. A suite's
 * driver keeps its own budget, signal handling and exit codes; `run` adds one summary line on
 * standard error after the entry returns, and `hook` and `child` add nothing. An entry that
 * returns 0 after SIGINT or SIGTERM arrived during its call exits with 128 plus the signal, so
 * an interrupted run never reads as passed. A shell drill runs as a bash child in the caller's
 * working directory, in its own process group, with inherited standard streams and BAANDER_ROOT
 * set; SIGINT and SIGTERM reach it, and it keeps the cleanup budget to act on them before the
 * group is killed. A preset's variables are set with putenv for the length of its call and
 * restored afterwards, so the driver and the processes it starts see them and the caller's
 * environment keeps its values.
 */
final class Command
{
    public const int USAGE = 2;
    public const int FAILURE = 70;

    private const string HELP = <<<'TEXT'
        Run Baander's test suites from one catalog.

        Usage:
          php scripts/test.php list
              Show every suite with its purpose, host requirements, image roles,
              time budget, artifact location and CI jobs.
          php scripts/test.php run SUITE [ARGUMENTS...]
              Run a suite. Arguments after the suite id reach it unchanged. After the
              suite returns, one line on standard error names it, its exit code and
              its duration.
          php scripts/test.php hook ID [ARGUMENTS...]
          php scripts/test.php child ID [ARGUMENTS...]
              Start an entry point that package code starts by id. These print no
              summary line.
          php scripts/test.php select [--base REF] [--head REF] [--format text|github]
              Name the CI check jobs that the changes since the base can affect, and
              why. Without --base, a scheduled or manual run selects every job and any
              other run uses the newest successful master run of ci.yaml whose commit
              is an ancestor of the head, read from the forge's runs API
              (GITHUB_SERVER_URL, GITHUB_API_URL, GITHUB_REPOSITORY, GITHUB_TOKEN,
              GITHUB_RUN_ID). Without --head, the changes reach the working tree,
              untracked files included. --format github appends one JOB=run|skip line
              per job to GITHUB_OUTPUT, and after any failure writes none and exits 0,
              so every job runs.
          php scripts/test.php select --replay COUNT
              Apply the selection to the newest COUNT master push runs on GitHub, each
              against the base it would have found, and print the check-job minutes
              it would have saved.
          php scripts/test.php --help

        A suite's exit code is the command's exit code. The command exits 2 on a usage
        error and 70 when it cannot read the catalog or start the suite. The catalog is
        packages/baander-configuration/resources/test-suites.json.

        TEXT;

    /** @var resource */
    private $output;
    /** @var resource */
    private $errors;
    private ?SuiteCatalog $suites = null;

    /**
     * @param array<string,Closure(list<string>,self):int> $drivers composed entries by driver key;
     *        a driver that runs other catalog entries, such as a chain, calls back through call()
     * @param array<string,string> $environment
     * @param resource|null $output
     * @param resource|null $errors
     */
    public function __construct(
        private readonly string $root,
        private readonly array $drivers,
        private readonly array $environment,
        private readonly ?string $catalog = null,
        $output = null,
        $errors = null,
    ) {
        $this->output = $output ?? STDOUT;
        $this->errors = $errors ?? STDERR;
    }

    /** The line `run` prints on standard error once the suite returns. */
    public static function summary(string $id, int $status, float $seconds): string
    {
        return sprintf('scripts/test.php run %s: %s (exit %d) in %.1f s', $id, $status === 0 ? 'passed' : 'failed', $status, $seconds);
    }

    /** @param list<string> $arguments */
    public function main(array $arguments): int
    {
        try {
            $invocation = Invocation::parse($arguments);
        } catch (InvalidArgumentException $error) {
            $this->error($error->getMessage() . ' See php scripts/test.php --help.');
            return self::USAGE;
        }
        if ($invocation->subcommand === Subcommand::Help) {
            fwrite($this->output, self::HELP);
            return 0;
        }
        if ($invocation->subcommand === Subcommand::Select) {
            return new Select($this->root, $this->environment, $this->catalog, $this->output, $this->errors)->main($invocation->arguments);
        }
        try {
            $catalog = $this->suites();
        } catch (Throwable $error) {
            $this->error('Cannot read the suite catalog: ' . $error->getMessage());
            return self::FAILURE;
        }
        if ($invocation->subcommand === Subcommand::List) {
            return $this->list($catalog);
        }
        $suite = $catalog->find($invocation->id);
        if ($suite === null || !$invocation->subcommand->admits($suite->kind)) {
            $this->error($this->refusal($invocation, $suite));
            return self::USAGE;
        }
        if ($invocation->subcommand !== Subcommand::Run) {
            return $this->invoke($suite, $invocation->arguments, []);
        }
        $started = hrtime(true);
        $status = $this->invoke($suite, $invocation->arguments, []);
        $this->error(self::summary($suite->id, $status, (hrtime(true) - $started) / 1e9));
        return $status;
    }

    /**
     * Runs a suite or preset for a driver that composes other entries, such as a chain's part.
     * Prints no summary line.
     *
     * @param list<string> $arguments
     * @param array<string,string> $environment variables to set while the entry runs; a preset's own win
     */
    public function call(string $id, array $arguments = [], array $environment = []): int
    {
        $suite = $this->suites()->find($id);
        if ($suite === null || !$suite->kind->runnable()) {
            throw new InvalidArgumentException('Unknown suite: ' . $id . '.');
        }
        return $this->invoke($suite, $arguments, $environment);
    }

    private function suites(): SuiteCatalog
    {
        return $this->suites ??= SuiteCatalog::load(array_keys($this->drivers), $this->catalog);
    }

    /**
     * @param list<string> $arguments
     * @param array<string,string> $environment
     */
    private function invoke(Suite $suite, array $arguments, array $environment): int
    {
        foreach ($suite->ini as $directive => $value) {
            if (ini_set($directive, $value) === false) {
                $this->error('Cannot start ' . $suite->id . ': PHP refused ' . $directive . '=' . $value . '.');
                return self::FAILURE;
            }
        }
        $driver = $suite->driver === null
            ? fn(array $arguments): int => $this->shell($suite, $arguments)
            : $this->drivers[$suite->driver];
        $previous = [];
        foreach ([...$environment, ...$suite->environment] as $name => $value) {
            $previous[$name] = getenv($name);
            putenv($name . '=' . $value);
        }
        $signals = new SignalScope();
        try {
            $status = $this->drive($driver, $suite->arguments($arguments));
            $signals->dispatch();
            $signal = $signals->receivedSignal();
            return $status === 0 && $signal !== null ? 128 + $signal : $status;
        } finally {
            $signals->close();
            foreach ($previous as $name => $value) {
                putenv($value === false ? $name : $name . '=' . $value);
            }
        }
    }

    /**
     * @param Closure(list<string>,self):int $driver
     * @param list<string> $arguments
     */
    private function drive(Closure $driver, array $arguments): int
    {
        try {
            return $driver($arguments, $this);
        } catch (InvalidArgumentException $error) {
            $this->error($error->getMessage());
            return self::USAGE;
        } catch (Throwable $error) {
            $this->error($error->getMessage());
            return 1;
        }
    }

    /**
     * Runs a shell drill's script with bash and returns its exit status. After a forwarded
     * signal it returns the status the drill's trap chose, or 128 plus the signal when the trap
     * exited 0 or the group was killed.
     *
     * @param list<string> $arguments
     */
    private function shell(Suite $suite, array $arguments): int
    {
        $script = $this->root . '/' . $suite->script;
        if (!is_file($script)) {
            $this->error('Cannot start ' . $suite->id . ': ' . $suite->script . ' does not exist.');
            return self::FAILURE;
        }
        $environment = getenv();
        $grace = ToolingConfiguration::forRepository($this->root, $environment)->budgets->seconds('cleanup');
        $executor = new EngineExecutor(new ExecutionContext($environment));
        try {
            // A thread-safe PHP build's chdir() moves only its virtual working directory, which a
            // child inherits only when it is passed explicitly.
            return $executor->run(new ProcessSpec(
                ['bash', $script, ...$arguments],
                cwd: getcwd() ?: null,
                environment: ['BAANDER_ROOT' => $this->root],
                timeout: null,
                passthrough: true,
                processGroup: true,
                terminationGrace: $grace,
            ), new CompletionPolicy(null))->exitCode;
        } catch (CommandFailure $failure) {
            $status = $failure->result?->exitCode;
            return $status !== null && $status !== 0 ? $status : $failure->getCode();
        } finally {
            $executor->close();
        }
    }

    private function refusal(Invocation $invocation, ?Suite $suite): string
    {
        $subcommand = $invocation->subcommand->value;
        if ($suite === null) {
            return $invocation->subcommand === Subcommand::Run
                ? 'Unknown suite: ' . $invocation->id . '. php scripts/test.php list shows the suites.'
                : 'Unknown ' . $subcommand . ': ' . $invocation->id . '.';
        }
        return $suite->id . ' is a ' . $suite->kind->value . '; start it with php scripts/test.php '
            . $suite->kind->subcommand() . ' ' . $suite->id . '.';
    }

    private function list(SuiteCatalog $catalog): int
    {
        try {
            $configuration = ToolingConfiguration::forRepository($this->root, $this->environment);
        } catch (Throwable $error) {
            $this->error('Cannot resolve the tooling configuration: ' . $error->getMessage());
            return self::FAILURE;
        }
        $requirements = [];
        $blocks = [];
        foreach ($catalog->listed() as $suite) {
            $requirements = [...$requirements, ...$suite->requirements];
            $lines = [
                $suite->id,
                '    ' . $suite->summary,
                ...($suite->base === null ? [] : ['    Preset of: ' . self::preset($suite)]),
                ...($suite->script === null || $suite->base !== null ? [] : ['    Script: ' . $suite->script]),
                ...($suite->environment === [] ? [] : ['    Environment: ' . self::pairs($suite->environment)]),
                ...($suite->switches === [] ? [] : ['    Switches: ' . self::switches($suite->switches)]),
                '    Needs: ' . self::names($suite->requirements),
                '    Images: ' . self::names($suite->images),
                ...($suite->browsers === [] ? [] : ['    Browsers: ' . implode(', ', $suite->browsers)]),
                '    Budget: ' . $suite->budget->describe($configuration),
                ...($suite->ini === [] ? [] : ['    PHP: ' . self::pairs($suite->ini)]),
                '    Artifacts: ' . ($suite->artifacts ?? 'none'),
                ...($suite->ci === [] ? [] : ['    CI jobs: ' . implode(', ', $suite->ci)]),
            ];
            $blocks[] = implode("\n", $lines) . "\n";
        }
        $legend = '';
        foreach (array_intersect_key($catalog->requirements(), array_flip($requirements)) as $name => $description) {
            $legend .= '    ' . $name . ': ' . $description . "\n";
        }
        fwrite($this->output, 'Suites, run with php scripts/test.php run SUITE [ARGUMENTS]:' . "\n\n" . implode("\n", $blocks));
        if ($legend !== '') {
            fwrite($this->output, "\nHost requirements:\n" . $legend);
        }
        return 0;
    }

    /** @param list<string> $names */
    private static function names(array $names): string
    {
        return $names === [] ? 'none' : implode(', ', $names);
    }

    /** @param array<string,string> $settings */
    private static function pairs(array $settings): string
    {
        $pairs = [];
        foreach ($settings as $name => $value) {
            $pairs[] = $name . '=' . $value;
        }
        return implode(', ', $pairs);
    }

    /** @param array<string,list<string>> $switches */
    private static function switches(array $switches): string
    {
        $described = [];
        foreach ($switches as $name => $values) {
            $described[] = $name . ' = ' . $values[0] . ' (default)' . ($values === [$values[0]] ? '' : ', ' . implode(', ', array_slice($values, 1)));
        }
        return implode('; ', $described);
    }

    /** The base suite and the arguments a preset adds, as `list` shows them. */
    private static function preset(Suite $suite): string
    {
        return implode(' ', [(string) $suite->base, ...$suite->arguments])
            . ($suite->defaultArguments === [] ? '' : '; without arguments: ' . implode(' ', $suite->defaultArguments));
    }

    private function error(string $message): void
    {
        fwrite($this->errors, $message . "\n");
    }
}
