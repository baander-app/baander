<?php

declare(strict_types=1);

namespace Baander\DevQualification\Fixtures\Qualification;

use Baander\Configuration\ApplicationLayout;
use Baander\Deployment\Presets\Configuration;
use Baander\Deployment\Presets\RedisCredentials;
use Baander\Containers\Docker\Client;
use RuntimeException;

final class Application
{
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
     * @param array<string, array<string,mixed>> $provisionedLibraries
     */
    public function __construct(private readonly Client $docker, private readonly array $deploymentState, array $provisionedLibraries = [])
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
     * @param array<string, mixed> $dataset
     * @param array<array<string,mixed>> $users
     * @return array<string, mixed>
     */
    public function provision(array $dataset, #[\SensitiveParameter] array $users): array
    {
        $run = self::datasetRun($dataset);
        if (count($users) !== 6 || !array_is_list($users)) {
            throw new RuntimeException('Provision six distinct fixture accounts, two for each overlap scenario');
        }
        $emails = [];
        foreach ($users as $user) {
            if (!is_string($user['email'] ?? null) || filter_var($user['email'], FILTER_VALIDATE_EMAIL) === false
                || !preg_match('/@(?:[a-z0-9-]+\.)*baander\.app$/iD', $user['email'])
                || !is_string($user['name'] ?? null) || trim($user['name']) === ''
                || !is_string($user['password'] ?? null) || mb_strlen($user['password']) < 8 || mb_strlen($user['password']) > 255
                || preg_match('/[\x00-\x1f\x7f]/', $user['password']) || trim($user['password']) !== $user['password']) {
                throw new RuntimeException('Invalid fixture account; use baander.app addresses and valid passwords');
            }
            $emails[] = strtolower($user['email']);
        }
        if (count(array_unique($emails)) !== 6) {
            throw new RuntimeException('Fixture accounts must be distinct across overlap scenarios');
        }
        $this->container('web');
        $oauth = $this->setupClient();
        $createdUsers = [];
        foreach ($users as $user) {
            $created = $this->console('app:user:create', [$user['email'], $user['name']], ['--password'], $user['password'] . "\n");
            self::publicId($created['publicId'] ?? null);
            if (($created['email'] ?? null) !== $user['email']) {
                throw new RuntimeException('User creation returned a different fixture account');
            }
            $createdUsers[] = ['publicId' => $created['publicId'], 'email' => $user['email'], 'name' => $user['name']];
        }
        $libraries = [];
        foreach (['music', 'movies', 'episodes'] as $role) {
            $spec = $dataset['libraries'][$role];
            $path = '/storage/media/' . $spec['path'];
            $library = $this->console('app:library:create', ['Qualification ' . $run . ' ' . $role, $path, $spec['type']], ['--slug=qualification-' . $run . '-' . $role]);
            self::publicId($library['publicId'] ?? null);
            if (($library['path'] ?? null) !== $path || ($library['type'] ?? null) !== $spec['type']) {
                throw new RuntimeException('Library creation returned different fixture storage');
            }
            $libraries[$role] = ['publicId' => $library['publicId'], 'path' => $path, 'type' => $spec['type']];
            foreach ($createdUsers as $user) {
                $grant = $this->console('app:library:member:grant', [$user['email'], $library['publicId']]);
                if (($grant['granted'] ?? null) !== true) {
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
        return ['libraries' => $libraries, 'users' => $createdUsers, 'oauth' => $oauth];
    }

    /** @param list<string> $libraryUuids
     * @return list<array<array-key,mixed>>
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
        $receipts = [];
        foreach ($libraryUuids as $id) {
            $receipts[] = $this->console('app:library:scan', [$this->librariesById[$id]['publicId']], timeout: 1800);
        }
        return $receipts;
    }

    /** @return array<array-key, mixed> */
    public function startMetadataSync(): array
    {
        $receipt = $this->console('app:metadata:sync');
        if (!is_int($receipt['jobsDispatched'] ?? null) || $receipt['jobsDispatched'] < 0 || !is_string($receipt['jobId'] ?? null) || $receipt['jobId'] === '') {
            throw new RuntimeException('Invalid fixture metadata dispatch receipt');
        }
        return ['scope' => 'all-libraries'] + $receipt;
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

    /** @return array{clientId:string,type:string} */
    private function setupClient(): array
    {
        $root = var_export($this->layout->root, true);
        $dotenv = var_export($this->layout->path('.env'), true);
        $probe = '<?php $root = ' . $root . '; require $root . "/vendor/autoload.php"; (new Symfony\\Component\\Dotenv\\Dotenv())->bootEnv(' . $dotenv . '); echo json_encode(["clientId" => $_SERVER["AUTH_SPA_CLIENT_ID"] ?? $_ENV["AUTH_SPA_CLIENT_ID"] ?? getenv("AUTH_SPA_CLIENT_ID")], JSON_THROW_ON_ERROR);';
        $effective = $this->json($this->execute(['exec', '-i', ...HostSampler::harnessLabel('probe'), $this->container('web'), 'php'], $probe, 15), 'login client configuration');
        if (($effective['clientId'] ?? null) !== 'baander_dev_spa_00001') {
            throw new RuntimeException('Qualification fixture requires the default AUTH_SPA_CLIENT_ID=baander_dev_spa_00001 for app:auth:setup-clients');
        }
        $this->execute(['exec', ...HostSampler::harnessLabel('workload'), $this->container('web'), 'php', $this->layout->path('bin/console'), 'app:auth:setup-clients', '--origin=' . $this->configuration->origin, '--no-interaction'], null, 60);
        $rows = $this->query("SELECT coalesce(jsonb_agg(jsonb_build_object('clientId', public_id, 'firstParty', first_party, 'passwordClient', password_client, 'revoked', revoked)), '[]'::jsonb) FROM oauth_clients WHERE public_id = 'baander_dev_spa_00001'");
        if (count($rows) !== 1 || ($rows[0]['firstParty'] ?? null) !== true || ($rows[0]['passwordClient'] ?? null) !== true || ($rows[0]['revoked'] ?? null) !== false) {
            throw new RuntimeException('Fixture login client is missing, revoked or not first-party');
        }
        return ['clientId' => 'baander_dev_spa_00001', 'type' => 'first_party'];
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
    private function console(string $command, array $arguments = [], array $options = [], #[\SensitiveParameter] ?string $input = null, float $timeout = 60): array
    {
        return $this->json($this->execute(['exec', '-i', ...HostSampler::harnessLabel('workload'), $this->container('web'), 'php', $this->layout->path('bin/console'), $command, ...$options, '--json', '--no-interaction', '--', ...$arguments], $input, $timeout), 'application command');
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
