<?php

declare(strict_types=1);

namespace Baander\DevCi\Suites;

use Baander\Process\Execution\CommandExecutor;
use Baander\Process\Execution\CompletionPolicy;
use Baander\Process\Execution\ProcessSpec;
use InvalidArgumentException;
use RuntimeException;

/**
 * Reads `ci.yaml` runs from the forge the environment names: GitHub's workflow runs API, or
 * Forgejo's `/actions/runs`, whose SHA field is `commit_sha` and whose scheduled runs may record
 * their ref without `refs/heads/`. Requests go through curl; the token reaches curl through its
 * standard input, never through the command line or output.
 */
final readonly class ForgeRuns
{
    public const int PAGE_SIZE = 50;
    private const string WORKFLOW = 'ci.yaml';
    private const string GITHUB = 'https://github.com';
    private const int CONNECT_TIMEOUT_SECONDS = 10;
    private const int TRANSFER_TIMEOUT_SECONDS = 60;

    private function __construct(
        private CommandExecutor $executor,
        public bool $github,
        private string $api,
        private string $repository,
        #[\SensitiveParameter]
        private string $token,
    ) {}

    /**
     * Reads GITHUB_SERVER_URL, GITHUB_API_URL, GITHUB_REPOSITORY and GITHUB_TOKEN; an unset server
     * means GitHub.
     *
     * @param array<string,string> $environment
     */
    public static function fromEnvironment(CommandExecutor $executor, array $environment): self
    {
        $github = ($environment['GITHUB_SERVER_URL'] ?? self::GITHUB) === self::GITHUB;
        $api = $environment['GITHUB_API_URL'] ?? ($github ? 'https://api.github.com' : '');
        $repository = $environment['GITHUB_REPOSITORY'] ?? '';
        $token = $environment['GITHUB_TOKEN'] ?? '';
        if (preg_match('~^https?://\S+$~', $api) !== 1) {
            throw new InvalidArgumentException('GITHUB_API_URL must name the forge API.');
        }
        if (preg_match('~^[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+$~', $repository) !== 1) {
            throw new InvalidArgumentException('GITHUB_REPOSITORY must name the repository as <owner>/<name>.');
        }
        if ($token === '' || preg_match('/[\x00-\x1f\x7f"\\\\]/', $token) === 1) {
            throw new InvalidArgumentException('GITHUB_TOKEN must hold a token that may read workflow runs.');
        }
        return new self($executor, $github, rtrim($api, '/'), $repository, $token);
    }

    /**
     * One page of `ci.yaml` runs that may be green bases, newest first. GitHub filters by branch
     * and status itself; every caller still checks CiRun::green().
     *
     * @return list<CiRun>
     */
    public function candidates(int $page): array
    {
        if ($this->github) {
            return $this->githubRuns(['branch' => 'master', 'status' => 'success', 'exclude_pull_requests' => 'true', 'per_page' => self::PAGE_SIZE, 'page' => $page]);
        }
        $document = $this->get('/repos/' . $this->repository . '/actions/runs', ['workflow_id' => self::WORKFLOW, 'limit' => self::PAGE_SIZE, 'page' => $page]);
        return array_map(self::forgejoRun(...), self::records($document, 'workflow_runs'));
    }

    /**
     * One page of the master push runs, newest first; GitHub only.
     *
     * @return list<CiRun>
     */
    public function pushes(int $page, int $size = self::PAGE_SIZE): array
    {
        $this->requireGithub();
        return $this->githubRuns(['branch' => 'master', 'event' => 'push', 'exclude_pull_requests' => 'true', 'per_page' => $size, 'page' => $page]);
    }

    /**
     * The minutes each job of a run took, matrix legs summed under their job id; GitHub only.
     * Jobs that never started or were skipped are absent.
     *
     * @return array<string,float>
     */
    public function jobMinutes(string $run): array
    {
        $this->requireGithub();
        $minutes = [];
        $document = $this->get('/repos/' . $this->repository . '/actions/runs/' . rawurlencode($run) . '/jobs', ['filter' => 'latest', 'per_page' => 100]);
        foreach (self::records($document, 'jobs') as $job) {
            $started = self::time($job['started_at'] ?? null);
            $completed = self::time($job['completed_at'] ?? null);
            if ($started === null || $completed === null || ($job['conclusion'] ?? null) === 'skipped') {
                continue;
            }
            $name = self::text($job, 'name');
            $id = strstr($name, ' (', true) ?: $name;
            $minutes[$id] = ($minutes[$id] ?? 0.0) + max(0, $completed - $started) / 60;
        }
        return $minutes;
    }

    /**
     * @param array<string,string|int> $query
     * @return list<CiRun>
     */
    private function githubRuns(array $query): array
    {
        $document = $this->get('/repos/' . $this->repository . '/actions/workflows/' . self::WORKFLOW . '/runs', $query);
        return array_map($this->githubRun(...), self::records($document, 'workflow_runs'));
    }

    /** @param array<mixed> $run */
    private function githubRun(array $run): CiRun
    {
        $origin = $run['head_repository']['full_name'] ?? null;
        return new CiRun(
            self::identifier($run['id'] ?? null),
            self::text($run, 'head_sha'),
            self::text($run, 'event'),
            self::text($run, 'head_branch'),
            ($run['status'] ?? null) === 'completed',
            ($run['conclusion'] ?? null) === 'success',
            is_string($origin) && strcasecmp($origin, $this->repository) === 0,
            self::time($run['created_at'] ?? null) ?? 0,
            self::time($run['updated_at'] ?? null) ?? 0,
        );
    }

    /** @param array<mixed> $run */
    private static function forgejoRun(array $run): CiRun
    {
        $ref = $run['prettyref'] ?? $run['ref'] ?? null;
        return new CiRun(
            self::identifier($run['id'] ?? null),
            self::text($run, 'commit_sha'),
            self::text($run, 'event'),
            is_string($ref) ? $ref : '',
            in_array($run['status'] ?? null, ['success', 'failure', 'cancelled', 'skipped'], true),
            ($run['status'] ?? null) === 'success',
            ($run['is_fork_pull_request'] ?? false) !== true,
            self::time($run['created'] ?? null) ?? 0,
            self::time($run['stopped'] ?? $run['updated'] ?? null) ?? 0,
        );
    }

    /** @param array<string,string|int> $query */
    private function get(string $path, array $query): mixed
    {
        $url = $this->api . $path . '?' . http_build_query($query);
        $response = $this->executor->run(
            new ProcessSpec(
                argv: [
                    'curl', '--silent', '--show-error', '--config', '-',
                    '--connect-timeout', (string) self::CONNECT_TIMEOUT_SECONDS,
                    '--max-time', (string) self::TRANSFER_TIMEOUT_SECONDS,
                    '--header', 'Accept: application/json',
                    '--write-out', '\n%{http_code}', $url,
                ],
                stdin: 'header = "Authorization: token ' . $this->token . "\"\n",
            ),
            new CompletionPolicy(null),
        );
        $cut = strrpos($response->stdout, "\n");
        $status = $cut === false ? '' : substr($response->stdout, $cut + 1);
        if ($response->exitCode !== 0 || preg_match('/^\d{3}$/', $status) !== 1) {
            throw new RuntimeException('The runs API gave no response' . ($response->stderr === '' ? '' : ': ' . trim($response->stderr)) . '.');
        }
        if ($status[0] !== '2') {
            throw new RuntimeException('The runs API answered HTTP ' . $status . ' for ' . $path . '.');
        }
        try {
            return json_decode(substr($response->stdout, 0, (int) $cut), true, flags: JSON_THROW_ON_ERROR);
        } catch (\JsonException $error) {
            throw new RuntimeException('The runs API answered with invalid JSON: ' . $error->getMessage(), previous: $error);
        }
    }

    private function requireGithub(): void
    {
        if (!$this->github) {
            throw new InvalidArgumentException('The replay reads GitHub runs; run it with GitHub\'s environment.');
        }
    }

    /** @return list<array<mixed>> */
    private static function records(mixed $document, string $key): array
    {
        $records = is_array($document) ? ($document[$key] ?? null) : null;
        if (!is_array($records) || !array_is_list($records)) {
            throw new RuntimeException('The runs API answered without ' . $key . '.');
        }
        return array_map(
            static fn(mixed $record): array => is_array($record) ? $record : throw new RuntimeException('The runs API answered with a malformed ' . $key . ' entry.'),
            $records,
        );
    }

    private static function identifier(mixed $value): string
    {
        return is_int($value) || (is_string($value) && preg_match('/^\d+$/', $value) === 1)
            ? (string) $value
            : throw new RuntimeException('The runs API answered with a run without an id.');
    }

    /** @param array<mixed> $record */
    private static function text(array $record, string $key): string
    {
        return is_string($record[$key] ?? null) ? $record[$key] : throw new RuntimeException('The runs API answered without ' . $key . '.');
    }

    private static function time(mixed $value): ?int
    {
        $time = is_string($value) && $value !== '' ? strtotime($value) : false;
        return $time === false ? null : $time;
    }
}
