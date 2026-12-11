<?php

declare(strict_types=1);

namespace Baander\DevQualification\Fixtures\Qualification;

use Baander\Configuration\ApplicationLayout;
use Baander\Deployment\Presets\Configuration;
use Baander\Deployment\Presets\RedisCredentials;
use Baander\Containers\Docker\Client;
use Baander\DevQualification\Acceptance\MediaClient;
use RuntimeException;

/**
 * The qualification's hold on a running deployment. Provisioning starts two consoles in web, the
 * operator's documented bootstrap of the login client and a super administrator; as that administrator
 * it then creates the accounts and libraries, grants access and starts the scans and the metadata sync
 * over HTTP, as the web app does. Catalog and queue reads go to PostgreSQL and Redis directly.
 */
final class Application
{
    /** The login client `app:auth:setup-clients` creates; sign-in issues tokens to the client AUTH_SPA_CLIENT_ID names. */
    private const string LOGIN_CLIENT = 'baander_dev_spa_00001';
    /** Each queue's stream and the Messenger transport's delayed set beside it, as the deployment configures them. */
    private const array QUEUE_STREAMS = ['async' => 'messages', 'scheduler' => 'scheduler_occurrences'];
    private const array QUEUE_KEYS = ['messages', 'messages__queue', 'scheduler_occurrences', 'scheduler_occurrences__queue'];
    private const string QUEUE_GROUP = 'baander';
    /**
     * Per stream: the delayed set's due and future counts and its oldest due score; the group's lag,
     * pending count and first unread entry; XINFO STREAM's group count bounds the walk. The application's
     * queue sampler runs the same reads.
     */
    private const string QUEUE_SCRIPT = <<<'LUA'
        local time = redis.call('TIME')
        local now = tonumber(time[1]) * 1000 + math.floor(tonumber(time[2]) / 1000)
        local queues = {}
        for index = 1, #KEYS, 2 do
            local stream, delayed = KEYS[index], KEYS[index + 1]
            local sample = {state = 'uninitialized', due = redis.call('ZCOUNT', delayed, '-inf', now), future = redis.call('ZCOUNT', delayed, '(' .. now, '+inf')}
            sample.dueScore = redis.call('ZRANGEBYSCORE', delayed, '-inf', now, 'WITHSCORES', 'LIMIT', 0, 1)[2]
            if redis.call('EXISTS', stream) == 1 then
                local info = redis.call('XINFO', 'STREAM', stream)
                local groups = 0
                for i = 1, #info, 2 do
                    if info[i] == 'groups' then groups = info[i + 1] end
                end
                if groups > 16 then
                    sample = {state = 'unavailable', fault = 'group_limit'}
                else
                    for _, details in ipairs(redis.call('XINFO', 'GROUPS', stream)) do
                        local group = {}
                        for i = 1, #details, 2 do group[details[i]] = details[i + 1] end
                        if group['name'] == ARGV[1] then
                            sample.pending = group['pending']
                            sample.state = 'unknown_lag'
                            if type(group['lag']) == 'number' and group['lag'] >= 0 then
                                sample.state = 'known'
                                sample.lag = group['lag']
                            end
                            local unread = redis.call('XRANGE', stream, '(' .. group['last-delivered-id'], '+', 'COUNT', 1)
                            if #unread > 0 then sample.firstUnread = unread[1][1] end
                        end
                    end
                end
            end
            queues[stream] = sample
        end
        return cjson.encode({now = now, queues = queues})
        LUA;
    private readonly Configuration $configuration;
    private readonly ApplicationLayout $layout;
    /** @var array<string, string> */
    private array $containers = [];
    /** @var array<string, array<string, mixed>> */
    private array $librariesById = [];

    /**
     * @param array<string, mixed> $deploymentState
     * @param MediaClient $http a client for the deployment's origin, where the browser driver plays
     * @param array<string, array<string,mixed>> $provisionedLibraries
     */
    public function __construct(private readonly Client $docker, private readonly array $deploymentState, private readonly MediaClient $http, array $provisionedLibraries = [])
    {
        if (($deploymentState['version'] ?? null) !== 1 || ($deploymentState['phase'] ?? null) !== 'running'
            || !is_string($deploymentState['owner'] ?? null) || $deploymentState['owner'] === ''
            || !is_string($deploymentState['composeFile'] ?? null) || !str_starts_with($deploymentState['composeFile'], '/')
            || !is_array($deploymentState['configuration'] ?? null) || !is_array($deploymentState['layout'] ?? null)
            || ($deploymentState['target'] ?? null) != $docker->target->toArray()) {
            throw new RuntimeException('Application requires the running deployment state on its captured Docker target');
        }
        $this->configuration = Configuration::fromArray($deploymentState['configuration']);
        $this->layout = ApplicationLayout::fromArray($deploymentState['layout']);
        if ($http->origin !== $this->configuration->origin) {
            throw new RuntimeException('The HTTP client must reach the deployment at its configured origin');
        }
        foreach ($provisionedLibraries as $role => $library) {
            self::uuid($library['id'] ?? null);
            self::publicId($library['publicId'] ?? null);
            $type = $role === 'music' ? 'music' : 'movie';
            if (!in_array($role, ['music', 'movies', 'episodes'], true) || ($library['type'] ?? null) !== $type
                || !is_string($library['path'] ?? null) || !preg_match('~^/storage/media/[a-z0-9][a-z0-9-]{0,47}/' . $role . '$~D', $library['path'])) {
                throw new RuntimeException('Invalid saved fixture library receipt');
            }
            $this->librariesById[$library['id']] = $library;
        }
    }

    /**
     * Runs the operator's bootstrap, signs in as its super administrator and provisions the fixture
     * accounts and libraries over HTTP.
     *
     * @param array<string, mixed> $dataset
     * @param array<array<string,mixed>> $users
     * @param array<string,mixed> $administrator
     * @return array<string, mixed>
     */
    public function provision(array $dataset, #[\SensitiveParameter] array $users, #[\SensitiveParameter] array $administrator): array
    {
        $run = self::datasetRun($dataset);
        if (count($users) !== 6 || !array_is_list($users)) {
            throw new RuntimeException('Provision six distinct fixture accounts, two for each overlap scenario');
        }
        foreach ([...$users, $administrator] as $account) {
            self::account($account);
        }
        $emails = array_map(static fn(array $user): string => strtolower($user['email']), [...$users, $administrator]);
        if (count(array_unique($emails)) !== 7) {
            throw new RuntimeException('Fixture accounts must be distinct across overlap scenarios and from the administrator');
        }
        $this->container('web');
        $oauth = $this->setupClient();
        $bootstrap = $this->console('app:user:create', [$administrator['email'], $administrator['name']], ['--password', '--role=super-admin', '--force'], $administrator['password'] . "\n");
        self::publicId($bootstrap['publicId'] ?? null);
        if (($bootstrap['email'] ?? null) !== $administrator['email'] || !in_array('ROLE_SUPER_ADMIN', (array) ($bootstrap['roles'] ?? []), true)) {
            throw new RuntimeException('The bootstrap console returned a different super administrator');
        }
        $this->signIn($administrator);
        $createdUsers = [];
        foreach ($users as $index => $user) {
            $created = $this->send('create fixture account ' . $index, 'POST', '/api/admin/users', 201, ['email' => $user['email'], 'password' => $user['password'], 'name' => $user['name'], 'roles' => ['ROLE_USER']], [$user['password']]);
            self::publicId($created['publicId'] ?? null);
            if (($created['email'] ?? null) !== $user['email'] || ($created['roles'] ?? null) !== ['ROLE_USER']) {
                throw new RuntimeException('User creation returned a different fixture account');
            }
            $createdUsers[] = ['publicId' => $created['publicId'], 'email' => $user['email'], 'name' => $user['name']];
        }
        $libraries = [];
        foreach (['music', 'movies', 'episodes'] as $role) {
            $spec = $dataset['libraries'][$role];
            $path = '/storage/media/' . $spec['path'];
            $library = $this->send('create the ' . $role . ' library', 'POST', '/api/libraries', 201, ['name' => 'Qualification ' . $run . ' ' . $role, 'path' => $path, 'type' => $spec['type'], 'filesystemType' => 'local', 'slug' => 'qualification-' . $run . '-' . $role]);
            self::publicId($library['publicId'] ?? null);
            if (($library['path'] ?? null) !== $path || ($library['type'] ?? null) !== $spec['type']) {
                throw new RuntimeException('Library creation returned different fixture storage');
            }
            $libraries[$role] = ['publicId' => $library['publicId'], 'path' => $path, 'type' => $spec['type']];
            foreach ($createdUsers as $index => $user) {
                $grant = $this->send('grant fixture account ' . $index . ' the ' . $role . ' library', 'PUT', '/api/admin/users/' . $user['publicId'] . '/libraries/' . $library['publicId'], 200);
                if (($grant['granted'] ?? null) !== true || ($grant['libraryId'] ?? null) !== $library['publicId']) {
                    throw new RuntimeException('Fixture library access was not granted');
                }
            }
        }
        $libraryList = array_values($libraries);
        $ids = implode(', ', array_map(static fn(array $library): string => self::literal($library['publicId']), $libraryList));
        $rows = $this->query("SELECT coalesce(jsonb_agg(jsonb_build_object('id', id, 'publicId', public_id, 'path', path, 'type', type) ORDER BY public_id), '[]'::jsonb) FROM libraries WHERE public_id IN ({$ids})");
        foreach ($libraries as $role => &$library) {
            $matches = array_values(array_filter($rows, static fn(array $row): bool => ($row['publicId'] ?? null) === $library['publicId']));
            if (count($matches) !== 1 || ($matches[0]['path'] ?? null) !== $library['path'] || ($matches[0]['type'] ?? null) !== $library['type']) {
                throw new RuntimeException('Fixture library catalog identity is missing or ambiguous');
            }
            self::uuid($matches[0]['id'] ?? null);
            $library['id'] = $matches[0]['id'];
            $this->librariesById[$library['id']] = $library;
        }
        unset($library);
        return ['libraries' => $libraries, 'users' => $createdUsers, 'administrator' => ['publicId' => $bootstrap['publicId'], 'email' => $administrator['email']], 'oauth' => $oauth];
    }

    /**
     * Signs in as the bootstrap super administrator through the login the web app uses.
     *
     * @param array<string,mixed> $administrator
     */
    public function signIn(#[\SensitiveParameter] array $administrator): void
    {
        self::account($administrator);
        self::step('sign in as the bootstrap administrator', fn(): array => $this->http->signIn($administrator['email'], $administrator['password']), [$administrator['password']]);
    }

    /**
     * Starts each library's scan as the web app's library page does; the deployment's consumer runs it.
     *
     * @param list<string> $libraryUuids
     * @return array{requestedAtEpochSeconds:float,libraries:list<array<string,mixed>>}
     */
    public function startScan(array $libraryUuids): array
    {
        if ($libraryUuids === [] || count($libraryUuids) > 3 || count(array_unique($libraryUuids)) !== count($libraryUuids)) {
            throw new RuntimeException('Select one to three provisioned fixture libraries for scanning');
        }
        foreach ($libraryUuids as $id) {
            self::uuid($id);
            if (!isset($this->librariesById[$id])) {
                throw new RuntimeException('Scan requested a library not provisioned by this helper');
            }
        }
        $ids = implode(', ', array_map(static fn(string $id): string => self::literal($id) . '::uuid', $libraryUuids));
        $rows = $this->query("SELECT coalesce(jsonb_agg(jsonb_build_object('id', id, 'publicId', public_id, 'path', path, 'type', type)), '[]'::jsonb) FROM libraries WHERE id IN ({$ids})");
        if (count($rows) !== count($libraryUuids)) {
            throw new RuntimeException('Saved fixture library catalog identity is missing');
        }
        foreach ($rows as $row) {
            $saved = $this->librariesById[$row['id'] ?? ''] ?? null;
            if ($saved === null || ($row['publicId'] ?? null) !== $saved['publicId'] || ($row['path'] ?? null) !== $saved['path'] || ($row['type'] ?? null) !== $saved['type']) {
                throw new RuntimeException('Saved fixture library catalog identity changed');
            }
        }
        $requestedAt = $this->databaseClock();
        $scans = [];
        foreach ($libraryUuids as $id) {
            $publicId = $this->librariesById[$id]['publicId'];
            $library = $this->send('start the scan of library ' . $publicId, 'POST', '/api/libraries/' . $publicId . '/scan', 202, []);
            if (($library['publicId'] ?? null) !== $publicId) {
                throw new RuntimeException('The scan request answered for another library');
            }
            $scans[] = ['publicId' => $publicId, 'scanStatus' => $library['scanStatus'] ?? null];
        }
        return ['requestedAtEpochSeconds' => $requestedAt, 'libraries' => $scans];
    }

    /**
     * Starts the metadata sync of every library as the web app's admin page does. The route answers
     * with the number of jobs it queued and no job ID; `metadataSyncJobs` finds them afterwards.
     *
     * @return array{scope:string,jobsDispatched:int,requestedAtEpochSeconds:float,answeredAtEpochSeconds:float}
     */
    public function startMetadataSync(): array
    {
        $requestedAt = $this->databaseClock();
        $sync = $this->send('start the metadata sync', 'POST', '/api/admin/metadata/trigger-sync', 200, []);
        $answeredAt = $this->databaseClock();
        if (!is_int($sync['jobsDispatched'] ?? null) || $sync['jobsDispatched'] < 0) {
            throw new RuntimeException('Invalid fixture metadata dispatch receipt');
        }
        return ['scope' => 'all-libraries', 'jobsDispatched' => $sync['jobsDispatched'], 'requestedAtEpochSeconds' => $requestedAt, 'answeredAtEpochSeconds' => $answeredAt];
    }

    /**
     * The library syncs of a metadata sync: the job monitor's rows for each `SyncLibraryMessage` a worker
     * started at or after the sync was requested. Only an administrator's metadata sync queues a library
     * sync, while artist and person syncs can come from other work.
     *
     * @return list<array<string,mixed>>
     */
    public function metadataSyncJobs(float $requestedAtEpochSeconds): array
    {
        if (!is_finite($requestedAtEpochSeconds) || $requestedAtEpochSeconds <= 0) {
            throw new RuntimeException('Invalid metadata sync request time');
        }
        $since = sprintf('%.6F', $requestedAtEpochSeconds);
        return $this->query("SELECT coalesce(jsonb_agg(jsonb_build_object('jobId', job_id, 'status', status) ORDER BY created_at, id), '[]'::jsonb) FROM job_monitors WHERE name = 'SyncLibraryMessage' AND created_at >= to_timestamp({$since})");
    }

    /** @param array<string, mixed> $dataset
     * @return array<string, mixed>
     */
    public function playbackSlots(array $dataset): array
    {
        $run = self::datasetRun($dataset);
        $playback = $dataset['playback'] ?? null;
        if (!is_array($playback) || !is_array($playback['originalVideos'] ?? null) || count($playback['originalVideos']) !== 2
            || !is_array($playback['copyVideos'] ?? null) || count($playback['copyVideos']) !== 2) {
            throw new RuntimeException('Missing fixture playback selection');
        }
        $paths = [...$playback['originalVideos'], ...$playback['copyVideos']];
        foreach (['music', 'audioOnlyCopy', 'noAudio', 'irregularKeyframes', 'nonzeroTimestamps', 'unsupportedAudio'] as $key) {
            $paths[] = $playback[$key] ?? null;
        }
        $paths[] = $playback['burnIn']['path'] ?? null;
        foreach ($paths as $path) {
            self::sourcePath($path, $run);
        }
        $paths = array_values(array_unique($paths));
        $files = $dataset['files'] ?? [];
        if (!is_array($files)) {
            throw new RuntimeException('Missing fixture source files');
        }
        $requested = [];
        foreach ($paths as $path) {
            $matches = array_values(array_filter($files, static fn(array $file): bool => ($file['path'] ?? null) === $path));
            if (count($matches) !== 1 || !in_array($matches[0]['kind'] ?? null, ['song', 'movie', 'episode'], true)) {
                throw new RuntimeException('Playback source does not name one fixture media file');
            }
            $kind = $matches[0]['kind'];
            $role = $kind === 'song' ? 'music' : ($kind === 'episode' ? 'episodes' : 'movies');
            $requested[] = ['path' => '/storage/media/' . $path, 'library' => '/storage/media/' . $run . '/' . $role, 'kind' => $kind === 'song' ? 'song' : 'video'];
        }
        $input = self::literal(json_encode($requested, JSON_THROW_ON_ERROR));
        $rows = $this->query(<<<SQL
            WITH requested AS (SELECT * FROM jsonb_to_recordset({$input}::jsonb) AS r(path text, library text, kind text)),
            playback_catalog AS (
                SELECT s.path, s.title, s.public_id AS "songPublicId", a.public_id AS "albumPublicId", NULL::text AS "moviePublicId", NULL::text AS "videoPublicId"
                FROM requested r JOIN songs s ON s.path = r.path JOIN albums a ON a.id = s.album_id JOIN libraries l ON l.id = a.library_id AND l.path = r.library AND l.type = 'music' WHERE r.kind = 'song'
                UNION ALL
                SELECT v.path, m.title, NULL::text, NULL::text, m.public_id, v.public_id
                FROM requested r JOIN videos v ON v.path = r.path JOIN movie_video mv ON mv.video_id = v.id JOIN movies m ON m.id = mv.movie_id JOIN libraries l ON l.id = m.library_id AND l.path = r.library AND l.type = 'movie' WHERE r.kind = 'video'
            ) SELECT coalesce(jsonb_agg(to_jsonb(c)), '[]'::jsonb) FROM (SELECT * FROM playback_catalog ORDER BY path LIMIT 17) c
            SQL);
        if (count($rows) !== count($paths)) {
            throw new RuntimeException('Fixture playback catalog is incomplete or ambiguous');
        }
        $byPath = [];
        foreach ($rows as $row) {
            $path = $row['path'] ?? null;
            if (!is_string($path) || isset($byPath[$path]) || !in_array($path, array_column($requested, 'path'), true) || !is_string($row['title'] ?? null)) {
                throw new RuntimeException('Invalid fixture playback catalog row');
            }
            $song = ($row['songPublicId'] ?? null) !== null;
            foreach ($song ? ['songPublicId', 'albumPublicId'] : ['moviePublicId', 'videoPublicId'] as $key) {
                self::publicId($row[$key] ?? null);
            }
            $row['route'] = $song ? '/albums/' . $row['albumPublicId'] : '/movies/' . $row['moviePublicId'];
            $byPath[$path] = $row;
        }
        $result = [];
        foreach (['originalVideos', 'copyVideos'] as $key) {
            $result[$key] = array_map(static fn(string $path): array => $byPath['/storage/media/' . $path], $playback[$key]);
        }
        foreach (['music', 'audioOnlyCopy', 'noAudio', 'irregularKeyframes', 'nonzeroTimestamps', 'unsupportedAudio'] as $key) {
            $result[$key] = $byPath['/storage/media/' . $playback[$key]];
        }
        $result['burnIn'] = $byPath['/storage/media/' . $playback['burnIn']['path']] + ['subtitleBurnIn' => true];
        return $result;
    }

    /**
     * Creates the first-party login client with the deployment's origin, the operator's first bootstrap
     * step. The console creates the client the default AUTH_SPA_CLIENT_ID names, so a deployment that
     * names another cannot sign in.
     *
     * @return array{clientId:string,type:string}
     */
    private function setupClient(): array
    {
        if (($this->configuration->environment['AUTH_SPA_CLIENT_ID'] ?? self::LOGIN_CLIENT) !== self::LOGIN_CLIENT) {
            throw new RuntimeException('Qualification fixture requires the default AUTH_SPA_CLIENT_ID=' . self::LOGIN_CLIENT . ' for app:auth:setup-clients');
        }
        $this->execute(['exec', ...HostSampler::harnessLabel('workload'), $this->container('web'), 'php', $this->layout->path('bin/console'), 'app:auth:setup-clients', '--origin=' . $this->configuration->origin, '--no-interaction'], null, 60);
        $rows = $this->query("SELECT coalesce(jsonb_agg(jsonb_build_object('clientId', public_id, 'firstParty', first_party, 'passwordClient', password_client, 'revoked', revoked)), '[]'::jsonb) FROM oauth_clients WHERE public_id = '" . self::LOGIN_CLIENT . "'");
        if (count($rows) !== 1 || ($rows[0]['firstParty'] ?? null) !== true || ($rows[0]['passwordClient'] ?? null) !== true || ($rows[0]['revoked'] ?? null) !== false) {
            throw new RuntimeException('Fixture login client is missing, revoked or not first-party');
        }
        return ['clientId' => self::LOGIN_CLIENT, 'type' => 'first_party'];
    }

    /**
     * The Messenger and scheduler queue depths, read as the application's queue sampler reads them: stream
     * and group metadata and the delayed set's counts, never a scan. One Redis client in the Redis
     * container answers for both queues, timed by the server's clock.
     *
     * @return array<string,array<string,mixed>>
     */
    public function queues(): array
    {
        $output = $this->execute(
            ['exec', ...HostSampler::harnessLabel('probe'), '--env', 'REDISCLI_AUTH', $this->container(RedisCredentials::SERVICE), 'redis-cli', '--user', RedisCredentials::USER,
                '--no-auth-warning', '--raw', 'EVAL', self::QUEUE_SCRIPT, (string) count(self::QUEUE_KEYS), ...self::QUEUE_KEYS, self::QUEUE_GROUP],
            null,
            10,
            ['REDISCLI_AUTH' => $this->configuration->environment['REDIS_PASSWORD']],
        );
        $document = $this->json($output, 'queue observation');
        $observations = [];
        foreach (self::QUEUE_STREAMS as $transport => $stream) {
            $observations[$transport] = self::queueObservation($document['queues'][$stream] ?? null, $document['now'] ?? null);
        }
        return $observations;
    }

    /** @return array<string,mixed> */
    private static function queueObservation(mixed $sample, mixed $now): array
    {
        if (!is_array($sample) || !is_int($now) || $now <= 0 || !in_array($sample['state'] ?? null, ['known', 'unknown_lag', 'uninitialized', 'unavailable'], true)) {
            throw new RuntimeException('Invalid fixture queue observation');
        }
        $observation = ['state' => $sample['state'], 'sampledAt' => $now / 1e3, 'unreadCount' => $sample['lag'] ?? null, 'pendingCount' => $sample['pending'] ?? null,
            'dueCount' => $sample['due'] ?? null, 'futureCount' => $sample['future'] ?? null,
            'oldestUnreadAgeSeconds' => is_string($sample['firstUnread'] ?? null) ? max(0, $now - (int) explode('-', $sample['firstUnread'], 2)[0]) / 1e3 : null,
            'oldestDueAgeSeconds' => is_numeric($sample['dueScore'] ?? null) ? max(0, $now - (float) $sample['dueScore']) / 1e3 : null,
            'fault' => $sample['fault'] ?? null];
        foreach (['unreadCount', 'pendingCount', 'dueCount', 'futureCount'] as $field) {
            $value = $observation[$field];
            if (($value !== null && (!is_int($value) || $value < 0)) || ($observation['state'] === 'known' && $value === null)) {
                throw new RuntimeException('Invalid fixture queue observation count');
            }
        }
        return $observation;
    }

    /**
     * Positional arguments follow the end-of-options marker: a generated public ID may begin with a
     * dash, which the console would otherwise parse as an option.
     *
     * @param list<string> $arguments
     * @param list<string> $options
     * @return array<array-key,mixed>
     */
    private function console(string $command, array $arguments = [], array $options = [], #[\SensitiveParameter] ?string $input = null): array
    {
        return $this->json($this->execute(['exec', '-i', ...HostSampler::harnessLabel('workload'), $this->container('web'), 'php', $this->layout->path('bin/console'), $command, ...$options, '--json', '--no-interaction', '--', ...$arguments], $input, 60), 'application command');
    }

    /**
     * One request as the signed-in administrator; any answer but the expected status stops provisioning.
     *
     * @param array<string,mixed>|null $payload
     * @param list<string> $withheld values the failure message must not carry
     * @return array<array-key,mixed> the response's data
     */
    private function send(string $step, string $method, string $path, int $expected, #[\SensitiveParameter] ?array $payload = null, #[\SensitiveParameter] array $withheld = []): array
    {
        return self::step($step, function () use ($method, $path, $expected, $payload): array {
            [$status, $document] = $this->http->request($path, $method, $payload);
            if ($status !== $expected || !is_array($document) || !is_array($document['data'] ?? null)) {
                throw new RuntimeException($method . ' ' . $path . ' returned HTTP ' . $status . ' where ' . $expected . ' was expected: ' . substr(json_encode($document, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES) ?: '', 0, 4096));
            }
            return $document['data'];
        }, $withheld);
    }

    /**
     * Runs one provisioning step and names it in a failure, with the values the step sent withheld.
     * The failure carries no previous exception, whose message would still hold them.
     *
     * @template T
     * @param \Closure(): T $action
     * @param list<string> $withheld
     * @return T
     */
    private static function step(string $step, \Closure $action, #[\SensitiveParameter] array $withheld = []): mixed
    {
        try {
            return $action();
        } catch (\Throwable $error) {
            throw new RuntimeException('Provisioning step "' . $step . '" failed: ' . str_replace($withheld, '[withheld]', $error->getMessage()));
        }
    }

    /** The database server's clock, the target host's, in seconds since the epoch. */
    private function databaseClock(): float
    {
        $epoch = $this->query("SELECT jsonb_build_array(jsonb_build_object('epochSeconds', extract(epoch FROM statement_timestamp())))")[0]['epochSeconds'] ?? null;
        if (!is_int($epoch) && !is_float($epoch)) {
            throw new RuntimeException('Invalid database clock reading');
        }
        return (float) $epoch;
    }

    /** @return list<array<string,mixed>> */
    private function query(string $sql): array
    {
        $env = $this->configuration->environment;
        $output = $this->execute(['exec', '-i', ...HostSampler::harnessLabel('probe'), $this->container('postgres'), 'psql', '-X', '-qAt', '-v', 'ON_ERROR_STOP=1', '-U', $env['DB_USERNAME'], '-d', $env['DB_DATABASE']], "BEGIN READ ONLY; SET LOCAL statement_timeout = '10s'; SET LOCAL lock_timeout = '1s'; SET LOCAL standard_conforming_strings = on;\n" . $sql . ";\nCOMMIT;", 15);
        $rows = $this->json($output, 'catalog lookup');
        if (!array_is_list($rows) || count($rows) > 17) {
            throw new RuntimeException('Invalid or unbounded fixture catalog lookup');
        }
        foreach ($rows as $row) {
            if (!is_array($row)) {
                throw new RuntimeException('Invalid fixture catalog row');
            }
        }
        return $rows;
    }

    private function container(string $service): string
    {
        if (isset($this->containers[$service])) {
            return $this->containers[$service];
        }
        $state = $this->deploymentState;
        $id = trim($this->execute(['compose', '--project-name', $this->configuration->name, '--file', $state['composeFile'], 'ps', '--quiet', $service], null, 15));
        if (!preg_match('/^[a-f0-9]{64}$/D', $id)) {
            throw new RuntimeException('Fixture requires one running immutable ' . $service . ' container');
        }
        $inspection = $this->json($this->execute(['inspect', $id], null, 15), 'container inspection');
        $container = $inspection[0] ?? null;
        $image = $state['images'][$service === 'web' ? 'application' : $service]['id'] ?? null;
        if (!is_array($container) || ($container['Id'] ?? null) !== $id || ($container['Image'] ?? null) !== $image
            || ($container['State']['Running'] ?? null) !== true || ($container['Config']['Labels']['org.baander.preset.owner'] ?? null) !== $state['owner']) {
            throw new RuntimeException('Fixture container ownership or image changed');
        }
        if ($service === 'web') {
            $mounts = array_values(array_filter($container['Mounts'] ?? [], static fn(array $mount): bool => ($mount['Destination'] ?? null) === '/storage/media'));
            if (count($mounts) !== 1 || ($mounts[0]['Type'] ?? null) !== 'volume' || ($mounts[0]['Name'] ?? null) !== $this->configuration->volumes['media'] || ($mounts[0]['RW'] ?? null) !== false) {
                throw new RuntimeException('Fixture media volume is not mounted read-only from the saved deployment');
            }
        }
        return $this->containers[$service] = $id;
    }

    /** @param list<string> $arguments
     * @param array<string,string>|null $env
     */
    private function execute(array $arguments, #[\SensitiveParameter] ?string $input, float $timeout, #[\SensitiveParameter] ?array $env = null): string
    {
        $result = $this->docker->run($arguments, env: $env, input: $input, timeout: $timeout, check: false);
        if ($result->exitCode !== 0 || $result->timedOut || $result->cancelled) {
            throw new RuntimeException('Qualification application operation failed; sensitive command output was withheld');
        }
        return $result->stdout;
    }

    /** @return array<array-key,mixed> */
    private function json(string $output, string $operation): array
    {
        if (strlen($output) > 262144) {
            throw new RuntimeException('Oversized fixture ' . $operation . ' response');
        }
        try {
            $data = json_decode(trim($output), true, 32, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new RuntimeException('Invalid fixture ' . $operation . ' response');
        }
        if (!is_array($data) || isset($data['error'])) {
            throw new RuntimeException('Invalid fixture ' . $operation . ' response');
        }
        return $data;
    }

    /** @param array<array-key,mixed> $account */
    private static function account(#[\SensitiveParameter] array $account): void
    {
        if (!is_string($account['email'] ?? null) || filter_var($account['email'], FILTER_VALIDATE_EMAIL) === false
            || !preg_match('/@(?:[a-z0-9-]+\.)*baander\.app$/iD', $account['email'])
            || !is_string($account['name'] ?? null) || trim($account['name']) === ''
            || !is_string($account['password'] ?? null) || mb_strlen($account['password']) < 8 || mb_strlen($account['password']) > 255
            || preg_match('/[\x00-\x1f\x7f]/', $account['password']) || trim($account['password']) !== $account['password']) {
            throw new RuntimeException('Invalid fixture account; use baander.app addresses and valid passwords');
        }
    }

    /** @param array<string,mixed> $dataset */
    private static function datasetRun(array $dataset): string
    {
        $run = $dataset['run'] ?? null;
        if (!is_string($run) || !preg_match('/^[a-z0-9][a-z0-9-]{0,47}$/D', $run)) {
            throw new RuntimeException('Invalid fixture dataset run');
        }
        foreach (['music' => 'music', 'movies' => 'movie', 'episodes' => 'movie'] as $role => $type) {
            if (($dataset['libraries'][$role]['path'] ?? null) !== $run . '/' . $role || ($dataset['libraries'][$role]['type'] ?? null) !== $type) {
                throw new RuntimeException('Invalid fixture library path or type');
            }
        }
        return $run;
    }

    private static function sourcePath(mixed $path, string $run): void
    {
        if (!is_string($path) || !str_starts_with($path, $run . '/') || strlen($path) > 4096 || preg_match('/[\x00-\x1f\x7f\\\\]/', $path)) {
            throw new RuntimeException('Invalid fixture media source path');
        }
        foreach (explode('/', $path) as $part) {
            if (in_array($part, ['', '.', '..'], true)) {
                throw new RuntimeException('Fixture source path escapes its dataset');
            }
        }
    }

    private static function publicId(mixed $id): void
    {
        if (!is_string($id) || !preg_match('/^[a-zA-Z0-9_-]{21}$/D', $id)) {
            throw new RuntimeException('Invalid fixture catalog public identifier');
        }
    }

    private static function uuid(mixed $id): void
    {
        if (!is_string($id) || !preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/iD', $id)) {
            throw new RuntimeException('Invalid fixture library UUID');
        }
    }

    private static function literal(string $value): string
    {
        return "'" . str_replace("'", "''", $value) . "'";
    }
}
