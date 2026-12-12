<?php

declare(strict_types=1);

namespace Baander\DevQualification\Tests;

use Baander\Configuration\ApplicationLayout;
use Baander\Configuration\ToolingConfiguration;
use Baander\Containers\Docker\Client;
use Baander\Containers\Docker\Target;
use Baander\Deployment\Presets\StateStore;
use Baander\DevQualification\Fixtures\MediaClient;
use Baander\DevQualification\Fixtures\Qualification\Application;
use Baander\DevQualification\Fixtures\Qualification\HostSampler;
use Baander\DevQualification\Fixtures\Qualification\Observer;
use Baander\DevQualification\Fixtures\Qualification\Qualification;
use Baander\DevQualification\Fixtures\Runtime;
use Baander\Filesystem\PrivateDirectory;
use Baander\Images\Inventory\Collector;
use PHPUnit\Framework\TestCase;

/**
 * The observer's request protocol, the maintenance poll and the maintenance sequence, against a Docker
 * client that records each command; the deployment's HTTP answers are logged to the same record.
 */
final class QualificationMaintenancePollTest extends TestCase
{
    private const array LIBRARIES = ['music' => '00000000-0000-4000-8000-000000000001', 'movies' => '00000000-0000-4000-8000-000000000002', 'episodes' => '00000000-0000-4000-8000-000000000003'];
    private const array PUBLIC_IDS = ['music' => 'MMMMMMMMMMMMMMMMMMMMM', 'movies' => 'VVVVVVVVVVVVVVVVVVVVV', 'episodes' => 'EEEEEEEEEEEEEEEEEEEEE'];
    private const array COUNTS = ['music' => 2000, 'movies' => 50, 'episodes' => 250];
    private string $root;
    private Runtime $runtime;
    private Client $docker;
    private ?Observer $observer = null;
    private int $signIns = 0;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/baander.app-poll-' . bin2hex(random_bytes(8));
        PrivateDirectory::prepare($this->root);
        $environment = ['QUALIFICATION_POLL_ROOT' => $this->root] + getenv();
        $this->runtime = new Runtime(dirname(__DIR__, 3), 120, $environment, ToolingConfiguration::resolve());
        $this->docker = new Client($this->runtime->executor, new Target(__DIR__ . '/Fixtures/qualification-poll-docker.php', 'unix:///run/baander.app-docker.sock', 'fixture-daemon', null, null), $environment);
    }

    protected function tearDown(): void
    {
        try {
            $this->observer?->stop();
        } finally {
            $this->runtime->close();
            Collector::remove($this->root);
        }
    }

    public function testAChangedRequestIsPublishedWithOneShellAndAnUnchangedOneStartsNothing(): void
    {
        $observer = $this->observer();
        $started = $observer->start(60);
        $created = $this->commands('create')[0]['argv'];
        self::assertContains('--log-driver', $created);
        self::assertContains(HostSampler::HARNESS_VARIABLE . '=observer', $created);
        self::assertSame(['-n', '-d', 'display_errors=0', '-d', 'memory_limit=64M', '-r'], array_slice($created, array_search('--entrypoint', $created, true) + 3, 6));
        $program = $created[array_search('-r', $created, true) + 1];
        self::assertStringContainsString("require '/srv/baander/packages/baander-dev-qualification/src/Fixtures/Qualification/HostSampler.php';", $program);
        self::assertStringNotContainsString('autoload', $program);

        $changed = $observer->update(['web' => 17], 'measured');
        $request = json_decode(file_get_contents($this->root . '/current.json'), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(['roles' => ['web' => 17], 'phase' => 'measured'], array_diff_key($request, ['request' => true]));
        self::assertSame($this->sampleCarrying($request['request']), $changed, 'The marker is the first sample that carries the request.');
        self::assertGreaterThan($started['monotonic'], $changed['monotonic']);
        $published = count($this->commands('sh'));

        $unchanged = $observer->update(['web' => 17], 'measured');
        self::assertCount($published, $this->commands('sh'), 'An unchanged request starts no process in the guest.');
        self::assertGreaterThan($changed['monotonic'], $unchanged['monotonic']);
        self::assertSame(2, $published);

        self::assertTrue($observer->stop()['normalExit']);
        $this->observer = null;
        self::assertCount(1, $this->commands('touch'));
        foreach ($this->commands('exec') as $command) {
            self::assertNotContains('php', $command['argv']);
        }
    }

    public function testAMaintenanceWaitStartsNoPhpPerPassAndBootsOneConsoleWhenItCompletes(): void
    {
        $this->reply([$this->snapshot(scanStatus: 'running'), $this->snapshot()]);
        [$qualification, $application, $state, $marker] = $this->wait();
        $completed = $this->waitMaintenance($qualification, $application, $state, $marker);
        self::assertTrue($completed['scan']['completed']);
        self::assertTrue($completed['metadata']['completed']);
        $passes = count($this->commands('psql'));
        self::assertSame(2, $passes);
        self::assertCount($passes, $this->commands('EVAL'));
        self::assertCount($passes, $this->commands('INFO'));
        self::assertCount(1, $this->commands('php'), 'The completing pass boots the one console.');
        self::assertCount(1, $this->commands('app:server:stats'));
        self::assertSame([], $this->commands('sh'), 'The observer already carries the measured request.');
        foreach ($this->commands('exec') as $command) {
            self::assertContains(HostSampler::HARNESS_VARIABLE . '=probe', $command['argv']);
        }
        $observations = $this->observations();
        self::assertCount(2, $observations);
        self::assertSame(['redis'], array_keys($observations[0]['diagnostics']));
        self::assertSame(['redis', 'web'], array_keys($observations[1]['diagnostics']));
        self::assertSame(0, $observations[1]['queues']['async']['unreadCount']);
    }

    public function testAFailedMaintenanceWaitReadsWebStatisticsOnceForTheFailure(): void
    {
        $this->reply([null]);
        [$qualification, $application, $state, $marker] = $this->wait();
        $failed = false;
        try {
            $this->waitMaintenance($qualification, $application, $state, $marker);
        } catch (\RuntimeException) {
            $failed = true;
        }
        self::assertTrue($failed, 'A failed database probe unexpectedly completed maintenance.');
        self::assertCount(1, $this->commands('php'));
        self::assertCount(1, $this->commands('app:server:stats'));
        $failure = $this->observations()[0];
        self::assertArrayHasKey('failure', $failure);
        self::assertSame([], $failure['diagnostics']['web']['missing_workers']);
        self::assertSame('noeviction', $failure['diagnostics']['redis']['maxmemory_policy']);
    }

    public function testTheFirstImportWaitsForCatalogIngestionAndSignsInAgainBeforeTheMetadataSync(): void
    {
        $this->reply([$this->snapshot()]);
        [$qualification, $application, $state, $marker] = $this->wait($this->exchange(...));
        // The cold start's completion wait lasts at least five seconds from the marker; an older
        // marker meets that minimum on the first poll, so the timeline does not depend on host speed.
        $marker['monotonic'] -= 6.0;
        $this->administrator();
        $application->signIn($this->administrator());
        $receipt = $this->sequence($qualification, 'firstImport', $application, $state, $marker);

        self::assertSame([
            'HTTP POST /api/auth/login',
            'library identity',
            'database clock',
            ...$this->scanRequests(),
            'database sample',
            'HTTP POST /api/auth/login',
            'database clock',
            'HTTP POST /api/admin/metadata/trigger-sync',
            'database clock',
            'database sample',
            'library syncs',
        ], $this->timeline(), 'The scans, their catalog ingestion, a fresh sign-in and the sync; the completion wait follows.');
        self::assertSame('DPoP fixture-token-2', $this->authorization('/api/admin/metadata/trigger-sync'), 'The sync carries the token of the sign-in made after the ingestion wait.');
        self::assertSame(['scanDispatch', 'catalogIngestion', 'metadataDispatch', 'maintenance', 'metadataJobs'], array_keys($receipt));
        self::assertSame(1796980223.5, $receipt['scanDispatch']['requestedAtEpochSeconds']);
        self::assertTrue($receipt['catalogIngestion']['scan']['completed']);
        self::assertSame(['scope' => 'all-libraries', 'jobsDispatched' => 5, 'requestedAtEpochSeconds' => 1796980223.5, 'answeredAtEpochSeconds' => 1796980223.5], $receipt['metadataDispatch']);
        self::assertTrue($receipt['maintenance']['metadata']['completed']);
        self::assertSame(['library-sync-1', 'library-sync-2', 'library-sync-3'], $receipt['metadataJobs']);
    }

    public function testAScenarioRequestsTheScansAndTheMetadataSyncTogetherUnderOneSignIn(): void
    {
        [$qualification, $application, $state] = $this->wait($this->exchange(...));
        $this->administrator();
        $receipt = $this->sequence($qualification, 'requestMaintenance', $application, $state);

        self::assertSame([
            'HTTP POST /api/auth/login',
            'library identity',
            'database clock',
            ...$this->scanRequests(),
            'database clock',
            'HTTP POST /api/admin/metadata/trigger-sync',
            'database clock',
        ], $this->timeline(), 'No catalog ingestion wait separates the sync from the scans.');
        self::assertSame('DPoP fixture-token-1', $this->authorization('/api/admin/metadata/trigger-sync'));
        self::assertSame(['scanDispatch', 'metadataDispatch'], array_keys($receipt));
        self::assertSame(5, $receipt['metadataDispatch']['jobsDispatched']);
    }

    private function observer(): Observer
    {
        return $this->observer = new Observer($this->docker, $this->runtime, $this->root . '/run', 'sha256:' . str_repeat('a', 64), ApplicationLayout::fromArray(['version' => 1, 'root' => '/srv/baander']), 128);
    }

    /**
     * A deployment, an application helper on it, a started observer already measuring, and the marker the
     * wait counts from; the command log starts empty.
     *
     * @param (\Closure(string, string, list<string>, ?string): (array{resource, list<string>}|null))|null $transport the deployment's HTTP answers; none by default
     * @return array{Qualification,Application,array<string,mixed>,array{monotonic:float,epochSeconds:float}}
     */
    private function wait(?\Closure $transport = null): array
    {
        $configuration = Qualification::validateConfiguration(['version' => 1, 'name' => 'baander-qualification', 'deployment' => [
            'version' => 2, 'name' => 'baander-qualification', 'capability' => 'remux',
            'size' => ['webWorkers' => 2, 'databaseSlots' => 4, 'ordinaryConsumers' => 1, 'sharedBuffersMiB' => 128, 'workMemMiB' => 4, 'copySlots' => 2],
            'origin' => 'http://baander.app:8080', 'listen' => ['address' => '127.0.0.1', 'port' => 8080],
            'images' => array_fill_keys(['application', 'worker', 'operator', 'postgres', 'gateway', 'redis'], 'baander/fixture:local'),
            'environment' => ['APP_SECRET' => 'private-app', 'STREAM_URL_HMAC_SECRET' => 'private-stream', 'AUTH_TOTP_ENCRYPTION_KEY' => 'cHJpdmF0ZS10b3RwLWVuY3J5cHRpb24ta2V5LTMyYiE=',
                'DB_USERNAME' => 'baander', 'DB_PASSWORD' => 'private-db', 'DB_DATABASE' => 'baander', 'REDIS_PASSWORD' => 'private-redis'],
        ], 'datasetRun' => 'repeatable-media', 'host' => ['constraintBytes' => 12 * 1024 ** 3, 'storage' => 'disposable VM disk', 'description' => 'four CPU twelve GiB VM']]);
        $deployment = ['version' => 1, 'phase' => 'running', 'owner' => 'fixture-owner', 'configuration' => $configuration['deployment'], 'composeFile' => $this->root . '/compose.json',
            'layout' => ['version' => 1, 'root' => '/srv/baander'], 'target' => $this->docker->target->toArray(), 'images' => ['redis' => ['id' => 'sha256:' . str_repeat('7', 64)], 'postgres' => ['id' => 'sha256:' . str_repeat('8', 64)]]];
        new StateStore($this->root . '/state/deployment')->save($deployment);
        $libraries = [];
        foreach (self::LIBRARIES as $role => $id) {
            $libraries[$role] = ['id' => $id, 'publicId' => self::PUBLIC_IDS[$role], 'path' => '/storage/media/repeatable-media/' . $role, 'type' => $role === 'music' ? 'music' : 'movie'];
        }
        $rows = array_values($libraries);
        file_put_contents($this->root . '/libraries.json', json_encode($rows, JSON_THROW_ON_ERROR));
        $state = ['provision' => ['libraries' => $libraries]];
        file_put_contents($this->root . '/queues.json', json_encode(['now' => 1_796_980_223_123, 'queues' => [
            'messages' => ['state' => 'known', 'lag' => 0, 'pending' => 0, 'due' => 0, 'future' => 0],
            'scheduler_occurrences' => ['state' => 'known', 'lag' => 0, 'pending' => 0, 'due' => 0, 'future' => 1, 'dueScore' => '1796980220123'],
        ]], JSON_THROW_ON_ERROR) . "\n");
        $observer = $this->observer();
        $observer->start(60);
        $marker = $observer->update([], 'measured');
        unlink($this->root . '/commands.jsonl');
        $transport ??= static fn(string $method, string $url, array $headers, ?string $body): ?array => throw new \LogicException('A maintenance wait sends no HTTP request.');
        $http = new MediaClient('http://baander.app:8080', null, $this->runtime->executor->context, $transport);
        return [new Qualification($this->runtime, $this->docker, $this->root . '/state', $configuration), new Application($this->docker, $deployment, $http, $libraries), $state, $marker];
    }

    /**
     * @param array<string,mixed> $state
     * @param array{monotonic:float,epochSeconds:float} $marker
     * @return array<string,mixed>
     */
    private function waitMaintenance(Qualification $qualification, Application $application, array $state, array $marker): array
    {
        PrivateDirectory::prepare($this->root . '/state/runs');
        return new \ReflectionMethod(Qualification::class, 'waitMaintenance')->invoke($qualification, $state, $application, $this->observer, $this->root . '/state/runs', $marker);
    }

    /**
     * Runs one of the qualification's maintenance sequences into an empty receipt: the cold start's
     * first import, which waits on the observer from the marker, or a scenario's requests.
     *
     * @param array<string,mixed> $state
     * @param array{monotonic:float,epochSeconds:float}|null $marker
     * @return array<string,mixed> the receipt as the sequence left it
     */
    private function sequence(Qualification $qualification, string $method, Application $application, array $state, ?array $marker = null): array
    {
        PrivateDirectory::prepare($this->root . '/state/runs');
        $receipt = [];
        $arguments = $marker === null ? [&$receipt, $application, $state] : [&$receipt, $state, $application, $this->observer, $this->root . '/state/runs', $marker];
        new \ReflectionMethod(Qualification::class, $method)->invokeArgs($qualification, $arguments);
        return $receipt;
    }

    /** @return array{email:string,name:string,password:string} the bootstrap administrator, saved where the qualification reads it */
    private function administrator(): array
    {
        $administrator = ['email' => 'qualification-administrator@baander.app', 'name' => 'Qualification administrator', 'password' => 'private-administrator-secret'];
        file_put_contents($this->root . '/state/administrator.json', json_encode($administrator, JSON_THROW_ON_ERROR));
        return $administrator;
    }

    /** @return list<string> the timeline entries of the three scan requests, in library order */
    private function scanRequests(): array
    {
        return array_map(static fn(string $publicId): string => 'HTTP POST /api/libraries/' . $publicId . '/scan', array_values(self::PUBLIC_IDS));
    }

    /** The Authorization header the request to the path carried. */
    private function authorization(string $path): ?string
    {
        $request = array_find($this->commands('HTTP'), static fn(array $command): bool => $command['argv'][2] === $path);
        return $request['argv'][3] ?? null;
    }

    /** @param list<array<string,mixed>|null> $snapshots The database probe's answer per pass; null fails it. */
    private function reply(array $snapshots): void
    {
        file_put_contents($this->root . '/snapshots.json', json_encode($snapshots, JSON_THROW_ON_ERROR));
    }

    /** @return array<string,mixed> */
    private function snapshot(string $scanStatus = 'completed'): array
    {
        $libraries = [];
        foreach (self::LIBRARIES as $role => $id) {
            $count = self::COUNTS[$role];
            $libraries[$role] = ['id' => $id, 'exists' => true, 'scanStatus' => $scanStatus, 'indexedFiles' => $count, 'indexedAvailableFiles' => $count, 'indexedUnavailableFiles' => 0,
                'songs' => $role === 'music' ? $count : 0, 'albums' => $role === 'music' ? 100 : 0, 'movies' => $role === 'music' ? 0 : $count, 'videos' => $role === 'music' ? 0 : $count,
                'songsWithMbid' => $role === 'music' ? $count : 0, 'albumsWithMbid' => $role === 'music' ? 100 : 0, 'moviesWithTmdbId' => 0, 'missingCatalogFiles' => 0, 'missingCatalogSamples' => []];
        }
        return ['version' => 1, 'observedAt' => '2026-12-11T10:30:23+00:00', 'libraries' => $libraries,
            'jobs' => ['count' => 1, 'groupCount' => 1, 'groups' => [['status' => 'finished', 'count' => 2300, 'retried' => 0, 'max_attempt' => 1]], 'failureSamples' => []],
            'outbox' => ['pending' => 0, 'dead' => 0, 'maxAttempts' => 0], 'schedules' => [], 'connections' => [],
            'database' => ['temp_files' => 0, 'temp_bytes' => 0, 'deadlocks' => 0, 'stats_reset' => null], 'vacuumTables' => [], 'vacuumProgress' => [],
            'settings' => ['max_connections' => ['setting' => '100']]];
    }

    /**
     * Answers as the deployment's web server: each sign-in issues the next token, a scan request is
     * accepted, and the metadata sync reports the jobs it queued. Each request joins the command record
     * with its Authorization header.
     *
     * @param list<string> $headers
     * @return array{resource, list<string>}
     */
    private function exchange(string $method, string $url, array $headers, ?string $body): array
    {
        $path = (string) parse_url($url, PHP_URL_PATH);
        $authorization = array_find($headers, static fn(string $header): bool => str_starts_with($header, 'Authorization: '));
        $this->record(['HTTP', $method, $path, $authorization === null ? '' : substr($authorization, 15)]);
        [$status, $document] = match (true) {
            $method . ' ' . $path === 'POST /api/auth/login' => [200, ['data' => ['accessToken' => 'fixture-token-' . ++$this->signIns, 'user' => ['email' => 'qualification-administrator@baander.app']]]],
            $method === 'POST' && preg_match('~^/api/libraries/([^/]+)/scan$~D', $path, $scan) === 1 => [202, ['data' => ['publicId' => $scan[1], 'scanStatus' => 'scanning']]],
            $method . ' ' . $path === 'POST /api/admin/metadata/trigger-sync' => [200, ['data' => ['jobsDispatched' => 5]]],
            default => [404, ['error' => ['message' => 'Not found']]],
        };
        $stream = fopen('php://memory', 'w+b') ?: throw new \RuntimeException('Cannot open the response body.');
        fwrite($stream, json_encode($document, JSON_THROW_ON_ERROR));
        rewind($stream);
        return [$stream, ['HTTP/1.1 ' . $status . ' Fixture', 'Content-Type: application/json']];
    }

    /** @param list<string> $argv */
    private function record(array $argv): void
    {
        file_put_contents($this->root . '/commands.jsonl', json_encode(['argv' => $argv, 'stdin' => ''], JSON_THROW_ON_ERROR) . "\n", FILE_APPEND | LOCK_EX);
    }

    /**
     * The record's HTTP requests and database reads, in order; the probes beside them are left out.
     *
     * @return list<string>
     */
    private function timeline(): array
    {
        $lines = @file($this->root . '/commands.jsonl', FILE_IGNORE_NEW_LINES) ?: [];
        $events = [];
        foreach ($lines as $line) {
            $command = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
            $events[] = match (true) {
                $command['argv'][0] === 'HTTP' => 'HTTP ' . $command['argv'][1] . ' ' . $command['argv'][2],
                !in_array('psql', $command['argv'], true) => null,
                str_contains($command['stdin'], 'statement_timestamp())))') => 'database clock',
                str_contains($command['stdin'], "name = 'SyncLibraryMessage'") => 'library syncs',
                str_contains($command['stdin'], 'FROM libraries WHERE id IN') => 'library identity',
                default => 'database sample',
            };
        }
        return array_values(array_filter($events, is_string(...)));
    }

    /**
     * The recorded Docker commands whose arguments include the word.
     *
     * @return list<array{argv:list<string>,stdin:string}>
     */
    private function commands(string $word): array
    {
        $lines = @file($this->root . '/commands.jsonl', FILE_IGNORE_NEW_LINES) ?: [];
        $commands = array_map(static fn(string $line): array => json_decode($line, true, flags: JSON_THROW_ON_ERROR), $lines);
        return array_values(array_filter($commands, static fn(array $command): bool => in_array($word, $command['argv'], true)));
    }

    /** @return array{monotonic:float,epochSeconds:float} */
    private function sampleCarrying(string $request): array
    {
        foreach (file($this->root . '/run/host-raw.jsonl', FILE_IGNORE_NEW_LINES) ?: [] as $line) {
            $sample = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
            if ($sample['request'] === $request) {
                return ['monotonic' => $sample['monotonic'], 'epochSeconds' => $sample['epochSeconds']];
            }
        }
        self::fail('No sample carries the request.');
    }

    /** @return list<array<string,mixed>> */
    private function observations(): array
    {
        $lines = file($this->root . '/state/runs/database.jsonl', FILE_IGNORE_NEW_LINES) ?: [];
        return array_map(static fn(string $line): array => json_decode($line, true, flags: JSON_THROW_ON_ERROR), $lines);
    }
}
