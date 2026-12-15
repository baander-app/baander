<?php

declare(strict_types=1);

namespace Baander\DevCi\Suites;

use Baander\Configuration\ToolingConfiguration;
use Closure;
use InvalidArgumentException;
use Throwable;

/**
 * `scripts/test.php`: lists the catalog and calls composed entries in this process. A suite's
 * driver keeps its own budget, signal handling and exit codes; `run` adds one summary line on
 * standard error after the entry returns, and `hook` and `child` add nothing.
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
          php scripts/test.php --help

        A suite's exit code is the command's exit code. The command exits 2 on a usage
        error and 70 when it cannot read the catalog or start the suite. The catalog is
        packages/baander-configuration/resources/test-suites.json.

        TEXT;

    /** @var resource */
    private $output;
    /** @var resource */
    private $errors;

    /**
     * @param array<string,Closure(list<string>):int> $drivers composed entries by driver key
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
        try {
            $catalog = SuiteCatalog::load(array_keys($this->drivers), $this->catalog);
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
        foreach ($suite->ini as $directive => $value) {
            if (ini_set($directive, $value) === false) {
                $this->error('Cannot start ' . $suite->id . ': PHP refused ' . $directive . '=' . $value . '.');
                return self::FAILURE;
            }
        }
        if ($invocation->subcommand !== Subcommand::Run) {
            return $this->call($suite, $invocation->arguments);
        }
        $started = hrtime(true);
        $status = $this->call($suite, $invocation->arguments);
        $this->error(self::summary($suite->id, $status, (hrtime(true) - $started) / 1e9));
        return $status;
    }

    /** @param list<string> $arguments */
    private function call(Suite $suite, array $arguments): int
    {
        try {
            return ($this->drivers[$suite->driver])($arguments);
        } catch (InvalidArgumentException $error) {
            $this->error($error->getMessage());
            return self::USAGE;
        } catch (Throwable $error) {
            $this->error($error->getMessage());
            return 1;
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
                '    Needs: ' . self::names($suite->requirements),
                '    Images: ' . self::names($suite->images),
                ...($suite->browsers === [] ? [] : ['    Browsers: ' . implode(', ', $suite->browsers)]),
                '    Budget: ' . $suite->budget->describe($configuration),
                ...($suite->ini === [] ? [] : ['    PHP: ' . self::settings($suite->ini)]),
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
    private static function settings(array $settings): string
    {
        $pairs = [];
        foreach ($settings as $directive => $value) {
            $pairs[] = $directive . '=' . $value;
        }
        return implode(', ', $pairs);
    }

    private function error(string $message): void
    {
        fwrite($this->errors, $message . "\n");
    }
}
