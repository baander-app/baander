<?php

declare(strict_types=1);

namespace Baander\DevCi\Suites;

use Baander\Configuration\Suites\SuiteFile;
use Baander\Process\Execution\EngineExecutor;
use Baander\Process\Execution\ExecutionContext;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * `scripts/test.php select`: the CI check jobs the changes since the base can affect. With
 * `--base`, the base is that revision; otherwise a scheduled or manual run runs everything and
 * any other run looks up its green base through the forge's runs API. With `--head` the changes
 * end at that revision, otherwise at the working tree, untracked files included. `--format
 * github` appends `<job>=run|skip` for every selectable job to GITHUB_OUTPUT; after any failure
 * past argument parsing it writes no output and exits 0, so every job runs. `--replay COUNT`
 * weighs the rules against past GitHub runs instead.
 */
final readonly class Select
{
    private const array FULL_RUNS = ['schedule' => 'a scheduled run', 'workflow_dispatch' => 'a manual run'];

    /**
     * @param array<string,string> $environment
     * @param resource $output
     * @param resource $errors
     */
    public function __construct(
        private string $root,
        private array $environment,
        private ?string $catalog,
        private mixed $output,
        private mixed $errors,
    ) {}

    /** @param list<string> $arguments */
    public function main(array $arguments): int
    {
        try {
            $options = SelectOptions::parse($arguments);
        } catch (InvalidArgumentException $error) {
            $this->line($this->errors, $error->getMessage() . ' See php scripts/test.php --help.');
            return Command::USAGE;
        }
        $executor = new EngineExecutor(new ExecutionContext($this->environment, $this->root));
        try {
            $selection = CheckSelection::fromFile(SuiteFile::load($this->catalog));
            $history = new GitHistory($executor, $this->root);
            if ($options->replay !== null) {
                new Replay(ForgeRuns::fromEnvironment($executor, $this->environment), $history, $selection)
                    ->run($options->replay, fn(string $line) => $this->line($this->output, $line));
                return 0;
            }
            $this->report($this->select($options, $selection, $history, $executor), $options);
            return 0;
        } catch (Throwable $error) {
            if ($options->github) {
                $this->line($this->errors, 'Selection failed, so every check runs: ' . $error->getMessage());
                return 0;
            }
            $this->line($this->errors, 'Selection failed: ' . $error->getMessage());
            return Command::FAILURE;
        } finally {
            $executor->close();
        }
    }

    /** @return array{Selection,list<string>} the selection and the lines that explain its base */
    private function select(SelectOptions $options, CheckSelection $selection, GitHistory $history, EngineExecutor $executor): array
    {
        $head = $options->head === null ? null : $history->commit($options->head);
        if ($options->base !== null) {
            $base = $history->commit($options->base);
            return [$selection->select($history->changed($base, $head)), ['Base: ' . $options->base . ' at ' . substr($base, 0, 12)]];
        }
        $full = self::FULL_RUNS[$this->environment['GITHUB_EVENT_NAME'] ?? ''] ?? null;
        if ($full !== null) {
            return [$selection->select([], $full), ['Base: none, ' . $full]];
        }
        try {
            $runs = ForgeRuns::fromEnvironment($executor, $this->environment);
        } catch (InvalidArgumentException $error) {
            return [$selection->select([], 'no green base: ' . $error->getMessage()), ['Base: none']];
        }
        $verdict = new GreenBase($runs->candidates(...), $history->contains(...))
            ->find($head ?? $history->commit('HEAD'), $this->environment['GITHUB_RUN_ID'] ?? null);
        $lines = array_map(static fn(string $note): string => 'Passed over ' . $note . '.', $verdict->passedOver);
        if ($verdict->run === null) {
            return [$selection->select([], 'no green base: ' . $verdict->reason), [...$lines, 'Base: none']];
        }
        return [$selection->select($history->changed($verdict->run->sha, $head)), [...$lines, 'Base: ' . $verdict->reason]];
    }

    /** @param array{Selection,list<string>} $result */
    private function report(array $result, SelectOptions $options): void
    {
        [$selection, $lines] = $result;
        if ($options->github) {
            $file = $this->environment['GITHUB_OUTPUT'] ?? '';
            $outputs = '';
            foreach ($selection->outputs() as $job => $output) {
                $outputs .= $job . '=' . $output . "\n";
            }
            if ($file === '' || file_put_contents($file, $outputs, FILE_APPEND) !== strlen($outputs)) {
                throw new RuntimeException('Cannot append the selection to GITHUB_OUTPUT.');
            }
        }
        foreach ([...$lines, ...$selection->describe()] as $line) {
            $this->line($this->output, $line);
        }
    }

    /** @param resource $stream */
    private function line(mixed $stream, string $line): void
    {
        fwrite($stream, $line . "\n");
    }
}
