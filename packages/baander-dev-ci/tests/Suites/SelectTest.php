<?php

declare(strict_types=1);

namespace Baander\DevCi\Tests\Suites;

use Baander\Configuration\Suites\SuiteFile;
use Baander\DevCi\Suites\Command;
use Baander\DevCi\Suites\ForgeRuns;
use Baander\Filesystem\PrivateDirectory;
use Baander\Images\Inventory\Collector;
use Baander\Process\Execution\CommandExecutor;
use Baander\Process\Execution\CompletionPolicy;
use Baander\Process\Execution\EngineExecutor;
use Baander\Process\Execution\ExecutionContext;
use Baander\Process\Execution\ProcessResult;
use Baander\Process\Execution\ProcessSpec;
use Baander\Process\Execution\RunningProcess;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SelectTest extends TestCase
{
    private const string TOKEN = 'runs-api-secret-5d1c8e';
    private const string ROUTER = <<<'PHP'
        <?php
        $uri = $_SERVER['REQUEST_URI'];
        file_put_contents(__DIR__ . '/requests.jsonl', json_encode(['uri' => $uri, 'authorization' => $_SERVER['HTTP_AUTHORIZATION'] ?? null]) . "\n", FILE_APPEND);
        foreach (json_decode((string) file_get_contents(__DIR__ . '/routes.json'), true) as [$needle, $status, $body]) {
            if (str_contains($uri, $needle)) {
                http_response_code($status);
                header('Content-Type: application/json');
                echo json_encode($body);
                return true;
            }
        }
        http_response_code(404);
        echo '{"message":"Not Found"}';
        return true;
        PHP;

    private string $work;
    private string $repository;
    private string $address;
    private EngineExecutor $executor;
    private ?RunningProcess $server = null;
    /** @var array<string,string> */
    private array $commits = [];
    /** @var resource */
    private $output;
    /** @var resource */
    private $errors;

    protected function setUp(): void
    {
        $this->work = sys_get_temp_dir() . '/baander-select-' . bin2hex(random_bytes(8));
        $this->repository = $this->work . '/checkout';
        PrivateDirectory::prepare($this->work . '/server');
        PrivateDirectory::prepare($this->repository);
        file_put_contents($this->work . '/server/router.php', self::ROUTER);
        $this->routes([]);
        $this->executor = new EngineExecutor(new ExecutionContext($this->environment(), $this->repository));
        $this->git('init', '--quiet', '--initial-branch=master');
        $this->commit('root', 'relay/tools/registry.py');
        $this->commit('older', 'relay/tools/inventory.py');
        $this->commit('newer', 'src/Kernel.php');
        $this->git('checkout', '--quiet', '-b', 'side', $this->commits['root']);
        $this->commit('side', 'ui/web/src/main.tsx');
        $this->git('checkout', '--quiet', 'master');
        $output = fopen('php://memory', 'w+');
        $errors = fopen('php://memory', 'w+');
        self::assertIsResource($output);
        self::assertIsResource($errors);
        $this->output = $output;
        $this->errors = $errors;
    }

    protected function tearDown(): void
    {
        if ($this->server !== null) {
            $this->executor->stop($this->server);
        }
        $this->executor->close();
        Collector::remove($this->work);
    }

    /**
     * @param array<string,string> $extra
     * @return array<string,string>
     */
    private function environment(array $extra = []): array
    {
        return [
            'PATH' => (string) getenv('PATH'),
            'HOME' => $this->work,
            'GIT_CONFIG_NOSYSTEM' => '1',
            'GIT_AUTHOR_NAME' => 'Baander CI',
            'GIT_AUTHOR_EMAIL' => 'ci@baander.app',
            'GIT_COMMITTER_NAME' => 'Baander CI',
            'GIT_COMMITTER_EMAIL' => 'ci@baander.app',
            ...$extra,
        ];
    }

    private function git(string ...$arguments): string
    {
        return $this->executor->run(new ProcessSpec(['git', '-C', $this->repository, ...$arguments]))->stdout;
    }

    private function commit(string $name, string $path): void
    {
        $file = $this->repository . '/' . $path;
        if (!is_dir(dirname($file))) {
            mkdir(dirname($file), 0700, true);
        }
        file_put_contents($file, $name . "\n");
        $this->git('add', $path);
        $this->git('commit', '--quiet', '-m', $name);
        $this->commits[$name] = trim($this->git('rev-parse', 'HEAD'));
    }

    /** @param list<array{string,int,mixed}> $routes response by URI substring, first match wins */
    private function routes(array $routes): void
    {
        file_put_contents($this->work . '/server/routes.json', json_encode($routes, JSON_THROW_ON_ERROR));
    }

    private function api(): string
    {
        if ($this->server === null) {
            $reservation = stream_socket_server('tcp://127.0.0.1:0', $errorCode, $error);
            self::assertIsResource($reservation, $error);
            $address = stream_socket_get_name($reservation, false);
            self::assertIsString($address);
            fclose($reservation);
            $this->address = $address;
            $this->server = $this->executor->start(new ProcessSpec(argv: [PHP_BINARY, '-S', $address, 'router.php'], cwd: $this->work . '/server', processGroup: true));
            $deadline = microtime(true) + 5;
            do {
                $socket = @stream_socket_client('tcp://' . $address, $errorCode, $error, 0.05);
                if ($socket === false) {
                    usleep(10000);
                }
            } while ($socket === false && microtime(true) < $deadline);
            self::assertIsResource($socket, 'The runs API stub did not start.');
            fclose($socket);
        }
        return 'http://' . $this->address;
    }

    /** @return list<array{uri:string,authorization:?string}> */
    private function requests(): array
    {
        $log = @file_get_contents($this->work . '/server/requests.jsonl');
        if ($log === false) {
            return [];
        }
        $lines = explode("\n", $log) |> array_filter(...);
        return array_values(array_map(static fn(string $line): array => json_decode($line, true, flags: JSON_THROW_ON_ERROR), $lines));
    }

    /**
     * @param list<string> $arguments
     * @param array<string,string> $environment
     */
    private function select(array $arguments, array $environment = []): int
    {
        return new Command($this->repository, [], $this->environment($environment), SuiteFile::path(), $this->output, $this->errors)
            ->main(['select', ...$arguments]);
    }

    /**
     * @param array<string,string> $environment
     * @return array<string,string>
     */
    private function github(array $environment = []): array
    {
        return ['GITHUB_API_URL' => $this->api(), 'GITHUB_REPOSITORY' => 'baander-app/baander', 'GITHUB_TOKEN' => self::TOKEN, ...$environment];
    }

    /** @return array<string,mixed> */
    private static function githubRun(int $id, string $sha, string $event = 'push', string $conclusion = 'success'): array
    {
        return [
            'id' => $id, 'head_sha' => $sha, 'event' => $event, 'head_branch' => 'master', 'status' => 'completed',
            'conclusion' => $conclusion, 'head_repository' => ['full_name' => 'baander-app/baander'],
            'created_at' => '2026-12-15T08:00:00Z', 'updated_at' => '2026-12-15T09:00:00Z',
        ];
    }

    /** @param resource $stream */
    private static function contents($stream): string
    {
        rewind($stream);
        return (string) stream_get_contents($stream);
    }

    /** @return array<string,string> */
    private function outputs(string $file): array
    {
        $outputs = [];
        foreach (array_filter(explode("\n", (string) file_get_contents($file))) as $line) {
            [$job, $value] = explode('=', $line, 2);
            $outputs[$job] = $value;
        }
        return $outputs;
    }

    public function testAnExplicitBaseAndHeadPrintTheBaseAndTheJobsTheRangeSelects(): void
    {
        self::assertSame(0, $this->select(['--base', $this->commits['older'], '--head', $this->commits['newer']]));
        $printed = self::contents($this->output);
        self::assertStringStartsWith('Base: ' . $this->commits['older'] . ' at ' . substr($this->commits['older'], 0, 12) . "\n1 changed path selects the jobs that claim them.\n", $printed);
        self::assertStringContainsString("  backend-runtime, backend-shard, quality-gate: run, changed src/Kernel.php (", $printed);
        self::assertStringContainsString("  frontend-quality, reader-browsers: skip (", $printed);
        self::assertSame('', self::contents($this->errors));
    }

    public function testTheGithubFormatAppendsOneOutputPerSelectableJob(): void
    {
        $file = $this->work . '/github-output';
        file_put_contents($file, "earlier=kept\n");
        self::assertSame(0, $this->select(['--base', $this->commits['older'], '--head', $this->commits['newer'], '--format', 'github'], ['GITHUB_OUTPUT' => $file]));
        $outputs = $this->outputs($file);
        self::assertSame('kept', $outputs['earlier']);
        self::assertCount(25, $outputs);
        self::assertSame('run', $outputs['backend-shard']);
        self::assertSame('skip', $outputs['frontend-quality']);
        self::assertSame('skip', $outputs['registry-quality']);
        self::assertArrayNotHasKey('build', $outputs);
    }

    public function testTheGithubFormatWritesNothingAndSucceedsAfterAnInternalError(): void
    {
        $file = $this->work . '/github-output';
        self::assertSame(0, $this->select(['--base', 'no-such-ref', '--format', 'github'], ['GITHUB_OUTPUT' => $file]));
        self::assertFileDoesNotExist($file);
        self::assertSame("Selection failed, so every check runs: Unknown revision: no-such-ref.\n", self::contents($this->errors));
    }

    public function testTheTextFormatFailsOnAnInternalError(): void
    {
        self::assertSame(Command::FAILURE, $this->select(['--base', 'no-such-ref']));
        self::assertSame("Selection failed: Unknown revision: no-such-ref.\n", self::contents($this->errors));
    }

    /** @return iterable<string,array{list<string>,string}> */
    public static function usageErrors(): iterable
    {
        yield 'an unknown option' => [['--bogus'], 'Unknown select option: --bogus.'];
        yield 'an unknown format' => [['--format', 'yaml'], '--format is text or github.'];
        yield 'a missing value' => [['--base'], '--base takes one value.'];
        yield 'a repeated option' => [['--base=a', '--base=b'], '--base takes one value.'];
        yield 'a replay count of zero' => [['--replay', '0'], '--replay takes a count from 1 to 999 and no other option.'];
        yield 'a replay with a base' => [['--replay', '5', '--base', 'HEAD'], '--replay takes a count from 1 to 999 and no other option.'];
    }

    /** @param list<string> $arguments */
    #[DataProvider('usageErrors')]
    public function testUsageErrorsExitTwo(array $arguments, string $message): void
    {
        self::assertSame(Command::USAGE, $this->select($arguments));
        self::assertSame($message . " See php scripts/test.php --help.\n", self::contents($this->errors));
    }

    public function testAScheduledRunSelectsEverythingWithoutAskingTheForge(): void
    {
        $file = $this->work . '/github-output';
        self::assertSame(0, $this->select(['--format', 'github'], $this->github(['GITHUB_EVENT_NAME' => 'schedule', 'GITHUB_OUTPUT' => $file])));
        self::assertSame(array_fill_keys(array_keys($this->outputs($file)), 'run'), $this->outputs($file));
        self::assertStringContainsString("Base: none, a scheduled run\nEvery check runs: a scheduled run.\n", self::contents($this->output));
        self::assertSame([], $this->requests());
    }

    public function testWithoutForgeAccessThereIsNoBaseAndEverythingRuns(): void
    {
        self::assertSame(0, $this->select([], ['GITHUB_REPOSITORY' => 'baander-app/baander']));
        self::assertStringContainsString(
            "Base: none\nEvery check runs: no green base: GITHUB_TOKEN must hold a token that may read workflow runs.\n",
            self::contents($this->output),
        );
    }

    public function testTheGreenBaseComesFromGithubPassingOverRunsThatAreNoAncestorAndTheCurrentRun(): void
    {
        $this->routes([['/actions/workflows/ci.yaml/runs', 200, ['total_count' => 4, 'workflow_runs' => [
            self::githubRun(40, $this->commits['newer']),
            self::githubRun(30, $this->commits['side']),
            self::githubRun(20, $this->commits['older']),
            self::githubRun(10, $this->commits['root']),
        ]]]]);
        self::assertSame(0, $this->select(['--head', $this->commits['newer']], $this->github(['GITHUB_RUN_ID' => '40'])));
        $printed = self::contents($this->output);
        self::assertStringStartsWith(
            'Passed over run 30 (push) at ' . substr($this->commits['side'], 0, 12) . ' is not an ancestor of ' . substr($this->commits['newer'], 0, 12) . " in this checkout.\n"
            . 'Base: run 20 (push) at ' . substr($this->commits['older'], 0, 12) . "\n1 changed path selects",
            $printed,
        );
        [$request] = $this->requests();
        self::assertSame('token ' . self::TOKEN, $request['authorization']);
        self::assertStringStartsWith('/repos/baander-app/baander/actions/workflows/ci.yaml/runs?branch=master&status=success&exclude_pull_requests=true&per_page=50&page=1', $request['uri']);
        self::assertStringNotContainsString(self::TOKEN, $printed . self::contents($this->errors));
    }

    public function testABaseAtTheHeadSelectsNothingAndSaysSo(): void
    {
        $this->routes([['/runs', 200, ['workflow_runs' => [self::githubRun(20, $this->commits['newer'])]]]]);
        self::assertSame(0, $this->select(['--head', $this->commits['newer']], $this->github()));
        self::assertStringContainsString("No path changed since the base, so no check runs.\n", self::contents($this->output));
    }

    public function testAnApiErrorSelectsEverythingWithItsReason(): void
    {
        $this->routes([['/runs', 502, ['message' => 'Bad Gateway']]]);
        $file = $this->work . '/github-output';
        self::assertSame(0, $this->select(['--format', 'github'], $this->github(['GITHUB_OUTPUT' => $file])));
        self::assertNotContains('skip', $this->outputs($file));
        self::assertStringContainsString(
            'Every check runs: no green base: the runs API failed: The runs API answered HTTP 502 for /repos/baander-app/baander/actions/workflows/ci.yaml/runs.',
            self::contents($this->output),
        );
    }

    public function testForgejoRunsAreReadFromItsOwnEndpointAndShape(): void
    {
        $this->routes([['/api/v1/repos/baander/baander/actions/runs', 200, ['total_count' => 2, 'workflow_runs' => [
            ['id' => 7, 'commit_sha' => $this->commits['side'], 'event' => 'schedule', 'prettyref' => 'master', 'status' => 'success', 'created' => '2026-12-15T08:00:00Z', 'stopped' => '2026-12-15T09:00:00Z'],
            ['id' => 6, 'commit_sha' => $this->commits['older'], 'event' => 'schedule', 'prettyref' => 'master', 'status' => 'success', 'created' => '2026-12-15T07:00:00Z', 'stopped' => '2026-12-15T08:00:00Z'],
        ]]]]);
        $environment = [
            'GITHUB_SERVER_URL' => 'https://forgejo.baander.app',
            'GITHUB_API_URL' => $this->api() . '/api/v1',
            'GITHUB_REPOSITORY' => 'baander/baander',
            'GITHUB_TOKEN' => self::TOKEN,
        ];
        self::assertSame(0, $this->select(['--head', $this->commits['newer']], $environment));
        self::assertStringContainsString('Base: run 6 (schedule) at ' . substr($this->commits['older'], 0, 12) . "\n", self::contents($this->output));
        self::assertStringStartsWith('/api/v1/repos/baander/baander/actions/runs?workflow_id=ci.yaml&limit=50&page=1', $this->requests()[0]['uri']);
    }

    public function testTheTokenReachesCurlOnlyThroughItsStandardInput(): void
    {
        $this->routes([['/runs', 200, ['workflow_runs' => []]]]);
        $recorder = new class ($this->executor) implements CommandExecutor {
            /** @var list<ProcessSpec> */
            public array $commands = [];

            public function __construct(private readonly CommandExecutor $inner) {}

            public function run(ProcessSpec $command, CompletionPolicy $policy = new CompletionPolicy()): ProcessResult
            {
                $this->commands[] = $command;
                return $this->inner->run($command, $policy);
            }

            public function start(ProcessSpec $command): RunningProcess
            {
                return $this->inner->start($command);
            }

            public function wait(RunningProcess $process, CompletionPolicy $policy = new CompletionPolicy()): ProcessResult
            {
                return $this->inner->wait($process, $policy);
            }

            public function stop(RunningProcess $process, int $signal = 15): ProcessResult
            {
                return $this->inner->stop($process, $signal);
            }
        };
        self::assertSame([], ForgeRuns::fromEnvironment($recorder, $this->github())->candidates(1));
        [$command] = $recorder->commands;
        self::assertSame('curl', $command->argv[0]);
        self::assertSame([], array_filter($command->argv, static fn(string $argument): bool => str_contains($argument, self::TOKEN)));
        self::assertSame('header = "Authorization: token ' . self::TOKEN . "\"\n", $command->stdin);
        self::assertSame([], array_filter($command->environment, static fn(string $value): bool => str_contains($value, self::TOKEN)));
    }

    public function testTheReplayWeighsSkippedJobsByEachRunsOwnTimings(): void
    {
        $push = static fn(int $id, string $sha, string $created): array => [...self::githubRun($id, $sha, conclusion: 'failure'), 'created_at' => $created, 'updated_at' => $created];
        $green = [...self::githubRun(10, $this->commits['root']), 'created_at' => '2026-12-15T07:00:00Z', 'updated_at' => '2026-12-15T07:30:00Z'];
        $this->routes([
            ['event=push', 200, ['workflow_runs' => [$push(30, $this->commits['newer'], '2026-12-15T09:00:00Z'), $push(20, $this->commits['older'], '2026-12-15T08:00:00Z')]]],
            ['status=success', 200, ['workflow_runs' => [$green]]],
            ['/runs/30/jobs', 200, ['jobs' => [
                ['name' => 'build', 'conclusion' => 'success', 'started_at' => '2026-12-15T09:00:00Z', 'completed_at' => '2026-12-15T09:30:00Z'],
                ['name' => 'backend-shard (1, stack-1)', 'conclusion' => 'failure', 'started_at' => '2026-12-15T09:30:00Z', 'completed_at' => '2026-12-15T09:40:00Z'],
                ['name' => 'backend-shard (2, stack-2)', 'conclusion' => 'success', 'started_at' => '2026-12-15T09:30:00Z', 'completed_at' => '2026-12-15T09:40:00Z'],
                ['name' => 'frontend-quality', 'conclusion' => 'success', 'started_at' => '2026-12-15T09:00:00Z', 'completed_at' => '2026-12-15T09:20:00Z'],
                ['name' => 'dsp-quality', 'conclusion' => 'skipped', 'started_at' => '2026-12-15T09:00:00Z', 'completed_at' => '2026-12-15T09:00:00Z'],
            ]]],
            ['/runs/20/jobs', 200, ['jobs' => [
                ['name' => 'registry-quality (release)', 'conclusion' => 'success', 'started_at' => '2026-12-15T08:00:00Z', 'completed_at' => '2026-12-15T08:10:00Z'],
                ['name' => 'frontend-quality', 'conclusion' => 'success', 'started_at' => '2026-12-15T08:00:00Z', 'completed_at' => '2026-12-15T08:30:00Z'],
            ]]],
        ]);
        self::assertSame(0, $this->select(['--replay', '2'], $this->github()));
        $lines = explode("\n", trim(self::contents($this->output)));
        self::assertCount(3, $lines);
        self::assertStringStartsWith('run 30 at ' . substr($this->commits['newer'], 0, 12) . ', base ' . substr($this->commits['root'], 0, 12) . ': skips frontend-quality, reader-browsers, qt-media-prefix, qt-client-quality, android-client-quality, dsp-quality; 20 of 40 check minutes.', $lines[0]);
        self::assertStringStartsWith('run 20 at ' . substr($this->commits['older'], 0, 12) . ', base ' . substr($this->commits['root'], 0, 12) . ': skips frontend-quality, reader-browsers, qt-media-prefix, qt-client-quality, android-client-quality, dsp-quality; 30 of 40 check minutes.', $lines[1]);
        self::assertSame('Selection would have saved 50 of 80 check-job minutes (62.5%) over 2 master push runs.', $lines[2]);
    }
}
