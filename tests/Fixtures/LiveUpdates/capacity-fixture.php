<?php

declare(strict_types=1);

use App\Auth\Infrastructure\Security\User\PasswordHasher;
use App\Catalog\Application\Dto\VideoSourceMetadata;
use App\Catalog\Domain\Service\VideoName\EpisodeNameParser;
use App\Tests\Fixtures\Auth\SignedDpopProof;
use App\Tests\Fixtures\WebRuntime\HttpExchange;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Infrastructure\Redis\RedisClientFactory;
use App\Transcode\Domain\ValueObject\VideoProbeResult;
use App\Transcode\Infrastructure\Preview\VideoTimelinePreview;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Tools\DsnParser;
use Symfony\Component\Dotenv\Dotenv;
use Symfony\Component\PasswordHasher\Hasher\PasswordHasherFactory;
use Symfony\Component\Process\Process;
use Symfony\Component\Yaml\Yaml;

require_once dirname(__DIR__, 3) . '/vendor/autoload.php';
require_once __DIR__ . '/ScanFixture.php';
require_once dirname(__DIR__) . '/Auth/SignedDpopProof.php';
require_once dirname(__DIR__) . '/WebRuntime/HttpExchange.php';

/** Scoped producer for real preview qualification; importing it never opens a connection. */
final class LiveCapacityFixture
{
    /** @var array<string, mixed> */
    private array $manifest = [];
    private ?Connection $projectorPause = null;
    private readonly ScanFixture $scan;
    private ?SignedDpopProof $observerKey = null;
    private ?string $observerAccessToken = null;

    public function __construct(
        private readonly Connection $connection,
        private readonly string $root,
        private readonly ?string $mediaRoot = null,
        ?RedisClientFactory $redis = null,
    ) {
        $this->scan = new ScanFixture($connection, $redis);
    }

    /**
     * @param array<string, mixed> $command
     * @param (Closure(array<string, mixed>): void)|null $progress
     * @return array<string, mixed>
     */
    public function execute(array $command, ?Closure $progress = null): array
    {
        $run = $command['run'] ?? bin2hex(random_bytes(10));
        if (!is_string($run) || preg_match('/\A[a-z0-9-]{1,48}\z/D', $run) !== 1) {
            throw new InvalidArgumentException('Invalid fixture run.');
        }
        $op = $command['op'] ?? '';
        $directory = $this->root . '/' . $run;
        if ($op === 'create') {
            return $this->create($run, $directory, ($command['superAdmin'] ?? false) === true);
        }
        $this->manifest = json_decode((string) file_get_contents($directory . '/manifest.json'), true, flags: JSON_THROW_ON_ERROR);
        return match ($op) {
            'observer-login' => $this->observerLogin(),
            'observer-get' => $this->observerGet((string) ($command['path'] ?? '')),
            'ordinary' => $this->produce(32, 0, (int) ($command['sequence'] ?? 1), $progress),
            'observer-notification' => $this->produce(1, 0, (int) ($command['sequence'] ?? 1), $progress, [$this->manifest['observer']]),
            'burst' => $this->produce((int) ($command['count'] ?? 10_000), (int) ($command['durationMs'] ?? 10_000), (int) ($command['sequence'] ?? 1), $progress),
            'catalog' => $this->catalog((int) ($command['albums'] ?? 10_000), (int) ($command['songs'] ?? 1000), (array) ($command['durations'] ?? [])),
            'change' => $this->change($command),
            'authority' => $this->authority($command),
            'projector' => $this->projector((bool) ($command['hold'] ?? false)),
            'sample' => $this->sample(),
            'prepare-scan' => $this->scan->prepare($this->manifest, $this->save(...)),
            'scan-status' => $this->scan->status($this->manifest, $this->save(...)),
            'cleanup' => $this->cleanup((int) ($command['waitMs'] ?? 30_000)),
            'party-people' => $this->partyPeople((array) ($command['people'] ?? [])),
            'party-settings' => $this->partySettings((array) ($command['settings'] ?? [])),
            'party-media' => $this->partyMedia($command),
            'party-adopt' => $this->partyAdopt((string) ($command['name'] ?? '')),
            'party-reports' => $this->partyReports((string) ($command['party'] ?? '')),
            default => throw new InvalidArgumentException('Unknown fixture operation.'),
        };
    }

    /** @return array<string, mixed> */
    private function observerLogin(): array
    {
        $origin = $this->observerOrigin();
        $key = new SignedDpopProof();
        $probe = $this->observerExchange('POST', '/api/auth/refresh', [
            'DPoP: ' . $key->create('POST', $origin . '/api/auth/refresh', 'no-access-token'),
        ], ['refreshToken' => 'nonce-probe-' . bin2hex(random_bytes(8))]);
        $probeBody = json_decode($probe->body, true, flags: JSON_THROW_ON_ERROR);
        $nonce = $probe->header('DPoP-Nonce');
        if ($probe->status() !== 400 || ($probeBody['error'] ?? null) !== 'use_dpop_nonce' || !is_string($nonce) || $nonce === '') {
            throw new RuntimeException('Observer nonce challenge failed with HTTP ' . $probe->status());
        }
        $started = microtime(true) * 1000;
        $response = $this->observerExchange('POST', '/api/auth/login', [
            'DPoP: ' . $key->createWithNonce('POST', $origin . '/api/auth/login', $nonce),
        ], ['email' => $this->manifest['observer']['email'], 'password' => $this->manifest['observer']['password']]);
        $attempts = [['startEpochMs' => $started, 'endEpochMs' => microtime(true) * 1000, 'status' => $response->status()]];
        if ($response->status() === 429) {
            $retryAfter = $response->header('Retry-After');
            if (!is_string($retryAfter) || !ctype_digit($retryAfter)) {
                throw new RuntimeException('Observer login rate limit supplied no numeric Retry-After.');
            }

            return ['authenticated' => false, 'status' => 429, 'loginAttempts' => $attempts, 'retryAfterSeconds' => (int) $retryAfter];
        }
        if ($response->status() !== 200) {
            throw new RuntimeException('Observer password login failed with HTTP ' . $response->status());
        }
        $body = json_decode($response->body, true, flags: JSON_THROW_ON_ERROR);
        $accessToken = $body['data']['accessToken'] ?? null;
        if (!is_string($accessToken) || $accessToken === '') {
            throw new RuntimeException('Observer login issued no access token.');
        }
        $this->observerKey = $key;
        $this->observerAccessToken = $accessToken;

        return ['authenticated' => true, 'status' => 200, 'loginAttempts' => $attempts];
    }

    /** @return array<string, mixed> */
    private function observerGet(string $path): array
    {
        if (!in_array($path, ['/api/debug/stats', '/api/notifications/', '/api/notifications/unread-count'], true)) {
            throw new InvalidArgumentException('Unknown observer read path.');
        }
        if ($this->observerKey === null || $this->observerAccessToken === null) {
            throw new RuntimeException('Observer must sign in before reading.');
        }
        $response = $this->observerExchange('GET', $path, [
            'Authorization: DPoP ' . $this->observerAccessToken,
            'DPoP: ' . $this->observerKey->create('GET', $this->observerOrigin() . $path, $this->observerAccessToken),
        ]);
        if ($response->status() !== 200) {
            throw new RuntimeException('Observer authoritative read failed with HTTP ' . $response->status());
        }
        $body = json_decode($response->body, true, flags: JSON_THROW_ON_ERROR);
        if (!is_array($body)) {
            throw new RuntimeException('Observer authoritative read returned invalid JSON shape.');
        }

        return $body;
    }

    private function observerOrigin(): string
    {
        $origin = getenv('BAANDER_LIVE_CAPACITY_API_ORIGIN');
        if ($origin !== 'http://127.0.0.1:9501') {
            throw new RuntimeException('Observer HTTP requires the managed CI runtime origin.');
        }

        return $origin;
    }

    /**
     * @param list<string> $headers
     * @param array<string, mixed>|null $payload
     */
    private function observerExchange(string $method, string $path, array $headers, ?array $payload = null): HttpExchange
    {
        return (new HttpExchange($this->observerOrigin() . $path, [
            ...$headers,
            'Accept: application/json',
            ...($payload === null ? [] : ['Content-Type: application/json']),
        ], $method, $payload === null ? null : json_encode($payload, JSON_THROW_ON_ERROR)))->complete(10);
    }

    public function close(): void
    {
        try {
            $this->releaseProjector();
        } finally {
            $this->connection->close();
        }
    }

    public static function wave(int $duration = 60): string
    {
        // Mono PCM, 8 kHz: enough for a real playback continuity check.
        $samples = str_repeat(pack('v', 0), 8000 * $duration);
        return 'RIFF' . pack('V', 36 + strlen($samples)) . 'WAVEfmt ' . pack('VvvVVvv', 16, 1, 1, 8000, 16_000, 2, 16)
            . 'data' . pack('V', strlen($samples)) . $samples;
    }

    /**
     * Creates the run's 32 users, its admin observer and its library. With $superAdmin the observer
     * also holds ROLE_SUPER_ADMIN, for browser checks of the views only a super admin sees.
     *
     * @return array<string, mixed>
     */
    private function create(string $run, string $directory, bool $superAdmin = false): array
    {
        $mediaDirectory = ($this->mediaRoot ?? $this->root) . '/' . $run;
        if (is_dir($directory)) {
            throw new RuntimeException('Run already exists; use its manifest to clean it first.');
        }
        if ($mediaDirectory !== $directory && file_exists($mediaDirectory)) {
            throw new RuntimeException('Owned media leaf already exists; choose a new run.');
        }
        if (!mkdir($directory, 0700, true)) {
            throw new RuntimeException('Cannot create private fixture manifest directory.');
        }
        $password = bin2hex(random_bytes(18));
        $users = [];
        for ($i = 0; $i < 33; ++$i) {
            $users[] = $this->identity() + ['email' => "live-$run-$i@baander.app", 'password' => $password, 'admin' => $i === 32];
        }
        $this->manifest = [
            'run' => $run, 'directory' => $directory, 'mediaDirectory' => $mediaDirectory,
            'users' => array_slice($users, 0, 32), 'observer' => $users[32],
            'library' => $this->identity() + ['slug' => 'live-' . $run, 'path' => $mediaDirectory],
            'playlist' => $this->identity(), 'album' => $this->identity(),
            'song' => $this->identity() + ['path' => $mediaDirectory . '/owned.wav'],
            'fileIndex' => ['id' => (string) new Uuid()],
            'job' => $this->identity(), 'albums' => [], 'songs' => [], 'notifications' => [],
            'collaborators' => [$this->identity(), $this->identity()], 'playlistSong' => $this->identity(),
        ];
        // Save ownership before any database write. Failed or interrupted runs remain recoverable.
        $this->save();
        if ($mediaDirectory !== $directory && (!mkdir($mediaDirectory, 0755, true) || !chmod($mediaDirectory, 0755))) {
            throw new RuntimeException('Fixture media needs app-writable MEDIA_STORAGE_PATH shared with source workers.');
        }
        $wave = self::wave();
        if (file_put_contents($this->manifest['song']['path'], $wave) !== strlen($wave) || !chmod($this->manifest['song']['path'], 0644)) {
            throw new RuntimeException('Cannot write worker-readable owned WAV in MEDIA_STORAGE_PATH.');
        }
        $hash = hash_file('xxh3', $this->manifest['song']['path']);
        if (!is_string($hash)) {
            throw new RuntimeException('Cannot hash the owned source observation.');
        }
        $this->manifest['song']['hash'] = $hash;
        $this->manifest['fileIndex'] += ['path' => $this->manifest['song']['path'], 'hash' => $hash, 'size' => filesize($this->manifest['song']['path']), 'modifiedAt' => filemtime($this->manifest['song']['path'])];
        $this->save();
        $configuration = Yaml::parseFile(dirname(__DIR__, 3) . '/config/packages/security.yaml');
        $hasher = new PasswordHasher(new PasswordHasherFactory($configuration['security']['password_hashers']));
        $hash = $hasher->hash($password);
        if (!$hasher->verify($password, $hash)) {
            throw new RuntimeException('Configured password hash did not verify.');
        }
        $adminRoles = $superAdmin ? ['ROLE_SUPER_ADMIN', 'ROLE_ADMIN', 'ROLE_USER'] : ['ROLE_ADMIN', 'ROLE_USER'];
        $this->connection->transactional(function () use ($users, $hash, $adminRoles): void {
            foreach ($users as $user) {
                $this->insert('users', $user, [
                    'name' => 'Live ' . $this->manifest['run'], 'email' => $user['email'], 'password' => $hash,
                    'roles' => json_encode($user['admin'] ? $adminRoles : ['ROLE_USER'], JSON_THROW_ON_ERROR),
                    'email_verified_at' => $this->now(),
                ]);
            }
            $this->insert('libraries', $this->manifest['library'], ['name' => 'Live ' . $this->manifest['run'], 'slug' => $this->manifest['library']['slug'], 'path' => $this->manifest['library']['path'], 'type' => 'music']);
            foreach ($users as $user) {
                $this->connection->insert('user_library_access', ['user_id' => $user['id'], 'library_id' => $this->manifest['library']['id']]);
            }
            $this->insertAlbum($this->manifest['album'], 0);
            $this->insertSong($this->manifest['song'], 0);
            $source = $this->manifest['fileIndex'];
            $this->connection->insert('library_file_index', ['id' => $source['id'], 'library_id' => $this->manifest['library']['id'], 'path' => $source['path'], 'hash' => $source['hash'], 'size' => $source['size'], 'extension' => 'wav', 'modified_at' => $source['modifiedAt'], 'discovered_at' => $this->now(), 'available' => 'true']);
            $this->insert('playlists', $this->manifest['playlist'], ['user_id' => $users[0]['id'], 'name' => 'Live playlist ' . $this->manifest['run'], 'is_collaborative' => true]);
            foreach ([1, 2] as $index) {
                $this->connection->insert('playlist_collaborators', ['id' => $this->manifest['collaborators'][$index - 1]['id'], 'playlist_id' => $this->manifest['playlist']['id'], 'user_id' => $users[$index]['id'], 'role' => 'editor', 'created_at' => $this->now(), 'updated_at' => $this->now()]);
            }
            $this->connection->insert('playlist_song', ['id' => $this->manifest['playlistSong']['id'], 'playlist_id' => $this->manifest['playlist']['id'], 'song_id' => $this->manifest['song']['id'], 'position' => 0, 'created_at' => $this->now(), 'updated_at' => $this->now()]);
            $this->connection->insert('job_monitors', ['id' => $this->manifest['job']['id'], 'job_id' => 'live-' . $this->manifest['run'], 'name' => 'Live qualification', 'queue' => 'fixture', 'status' => 'queued', 'created_at' => $this->now(), 'updated_at' => $this->now()]);
        });
        return $this->manifest;
    }

    /**
     * @param array<array-key, mixed> $durationValues
     * @return array<string, mixed>
     */
    private function catalog(int $albums, int $songs, array $durationValues = []): array
    {
        if ($albums < 1 || $songs < 1 || $this->manifest['albums'] !== [] || $this->manifest['songs'] !== []) {
            throw new InvalidArgumentException('Catalog needs positive totals and may be populated once.');
        }
        if (!array_is_list($durationValues)) {
            throw new InvalidArgumentException('Fixture durations must be a list.');
        }
        $durations = [];
        foreach ($durationValues as $duration) {
            if (!is_int($duration) || $duration < 1 || $duration > 300) {
                throw new InvalidArgumentException('Fixture durations must be integer seconds between 1 and 300.');
            }
            $durations[] = $duration;
        }
        foreach (array_unique($durations) as $duration) {
            if ($duration === 60) {
                continue;
            }
            $path = $this->manifest['mediaDirectory'] . '/duration-' . $duration . '.wav';
            $this->manifest['audioVariants'][$duration] = ['id' => (string) new Uuid(), 'path' => $path];
        }
        $this->save();
        foreach ($this->manifest['audioVariants'] ?? [] as $duration => $source) {
            $wave = self::wave((int) $duration);
            if (file_put_contents($source['path'], $wave) !== strlen($wave) || !chmod($source['path'], 0644)) {
                throw new RuntimeException('Cannot write worker-readable fixture duration variant.');
            }
            $this->manifest['audioVariants'][$duration] = $source + ['hash' => hash_file('xxh3', $source['path']), 'size' => strlen($wave), 'modifiedAt' => filemtime($source['path'])];
        }
        for ($i = 1; $i < $albums; ++$i) {
            $this->manifest['albums'][] = $this->identity();
        }
        for ($i = 1; $i < $songs; ++$i) {
            $this->manifest['songs'][] = $this->identity();
        }
        $this->save();
        $start = microtime(true) * 1000;
        $this->connection->transactional(function () use ($durations): void {
            foreach ($this->manifest['albums'] as $i => $album) {
                $this->insertAlbum($album, $i + 1);
            }
            foreach ($this->manifest['songs'] as $i => $song) {
                $duration = $durations === [] ? 60 : $durations[($i + 1) % count($durations)];
                $this->insertSong($song, $i + 1, $duration);
            }
            foreach ($this->manifest['audioVariants'] ?? [] as $source) {
                $this->connection->insert('library_file_index', ['id' => $source['id'], 'library_id' => $this->manifest['library']['id'], 'path' => $source['path'], 'hash' => $source['hash'], 'size' => $source['size'], 'extension' => 'wav', 'modified_at' => $source['modifiedAt'], 'discovered_at' => $this->now(), 'available' => 'true']);
            }
        });
        return ['albums' => $albums, 'songs' => $songs, 'createdSongs' => array_map(static fn (array $song): array => ['id' => $song['id'], 'publicId' => $song['publicId']], $this->manifest['songs']), 'library' => $this->manifest['library'], 'album' => $this->manifest['album'], 'song' => $this->manifest['song'], 'commitStartEpochMs' => $start, 'commitEndEpochMs' => microtime(true) * 1000];
    }

    /**
     * @param (Closure(array<string, mixed>): void)|null $progress
     * @param list<array{id: string}>|null $recipients
     * @return array<string, mixed>
     */
    private function produce(int $count, int $durationMs, int $sequence, ?Closure $progress, ?array $recipients = null): array
    {
        $recipients ??= $this->manifest['users'];
        if ($count < 1 || $durationMs < 0) {
            throw new InvalidArgumentException('Count must be positive and duration nonnegative.');
        }
        $notifications = [];
        for ($i = 0; $i < $count; ++$i) {
            $notifications[] = $this->identity();
        }
        $this->manifest['notifications'] = [...$this->manifest['notifications'], ...$notifications];
        $this->save();
        $expected = $this->notificationState($recipients);
        $started = microtime(true) * 1000;
        $captured = 0;
        $first = null;
        $last = null;
        // A transaction tells each recipient once, so a capture for each notification takes one of each recipient.
        $most = count($recipients);
        for ($offset = 0; $offset < $count; $offset += $most) {
            $batchSize = min($most, $count - $offset);
            // A batch starts with its slot, so the time it takes is not lateness while it fits the slot.
            $sleep = $started + $offset / $count * $durationMs - microtime(true) * 1000;
            if ($sleep > 0) {
                usleep((int) ($sleep * 1000));
            }
            $this->connection->beginTransaction();
            try {
                for ($i = $offset; $i < $offset + $batchSize; ++$i) {
                    $recipientIndex = $i % count($recipients);
                    $user = $recipients[$recipientIndex];
                    $title = 'Live ' . $this->manifest['run'] . " $sequence:$i";
                    $this->connection->insert('notifications', [
                        'id' => $notifications[$i]['id'], 'public_id' => $notifications[$i]['publicId'], 'user_id' => $user['id'],
                        'category' => 'background_jobs', 'event_type' => 'live-qualification', 'title' => $title, 'body' => $title,
                        // Monotonic timestamp per row gives deterministic newest-row ordering.
                        'created_at' => (new DateTimeImmutable())->modify('+' . $i . ' microseconds')->format('Y-m-d H:i:s.uP'),
                    ]);
                    ++$expected[$recipientIndex]['count'];
                    $expected[$recipientIndex]['title'] = $title;
                }
                // A concurrent projector may remove older rows.
                $actual = (int) $this->connection->fetchOne('SELECT count(*) FROM query_change_inbox WHERE transaction_id = pg_current_xact_id()');
                if ($actual !== $batchSize) {
                    throw new RuntimeException("Expected $batchSize captures, observed $actual.");
                }
                $commitStart = microtime(true) * 1000;
                $this->connection->commit();
                $last = ['commitStartEpochMs' => $commitStart, 'commitEndEpochMs' => microtime(true) * 1000];
                $first ??= $last;
                $captured += $actual;
            } catch (Throwable $error) {
                if ($this->connection->isTransactionActive()) {
                    $this->connection->rollBack();
                }
                throw $error;
            }
            if ($progress !== null && $durationMs > 0) {
                $progress(['inserted' => min($offset + $batchSize, $count), 'capturedRows' => $captured, 'users' => $expected, ...$last, 'sample' => $this->sample()]);
            }
        }
        $observed = $this->notificationState($recipients);
        if ($expected !== $observed) {
            throw new RuntimeException('Committed notification counts or newest markers differ from producer expectations.');
        }
        return ['inserted' => $count, 'capturedRows' => $captured, 'producerStartedEpochMs' => $started, 'durationMs' => microtime(true) * 1000 - $started, 'plannedDurationMs' => $durationMs, 'firstCommit' => $first, ...$last, 'users' => $observed, 'producerErrors' => [], 'sample' => $this->sample()];
    }

    /**
     * @param array<string, mixed> $command
     * @return array<string, mixed>
     */
    private function change(array $command): array
    {
        $target = $command['target'] ?? 'album';
        $value = (string) ($command['value'] ?? 'Changed ' . bin2hex(random_bytes(4)));
        $start = microtime(true) * 1000;
        $result = $this->connection->transactional(function () use ($target, $value, $command): array {
            if ($target === 'notification') {
                $id = $this->connection->fetchOne('SELECT id FROM notifications WHERE user_id = ? ORDER BY created_at DESC LIMIT 1', [$this->manifest['users'][(int) ($command['userIndex'] ?? 0)]['id']]);
                if (!$id) {
                    throw new RuntimeException('Create notifications with ordinary first.');
                }
                $this->connection->update('notifications', ['is_read' => true], ['id' => $id]);
                return ['id' => $id, 'isRead' => true];
            }
            [$table, $field] = match ($target) {
                'album' => ['albums', 'title'],
                'playlist' => ['playlists', 'name'],
                'job' => ['job_monitors', 'status'],
                default => throw new InvalidArgumentException('Unknown change target.'),
            };
            $data = [$field => $value, 'updated_at' => $this->now()];
            $this->connection->update($table, $data, ['id' => $this->manifest[$target]['id']]);
            return $this->manifest[$target] + $data;
        });
        return ['target' => $target, 'value' => $value, 'entity' => $result, 'commitStartEpochMs' => $start, 'commitEndEpochMs' => microtime(true) * 1000];
    }

    /**
     * @param array<string, mixed> $command
     * @return array<string, mixed>
     */
    private function authority(array $command): array
    {
        $index = (int) ($command['userIndex'] ?? 1);
        $user = $this->manifest['users'][$index] ?? throw new InvalidArgumentException('Unknown owned user.');
        $grant = (bool) ($command['grant'] ?? false);
        $target = $command['target'] ?? 'library';
        $start = microtime(true) * 1000;
        $this->connection->transactional(function () use ($target, $user, $grant): void {
            if ($target === 'account') {
                $this->connection->update('users', ['disabled' => !$grant, 'updated_at' => $this->now()], ['id' => $user['id']]);
                return;
            }
            if ($target === 'library') {
                $this->connection->delete('user_library_access', ['user_id' => $user['id'], 'library_id' => $this->manifest['library']['id']]);
                if ($grant) {
                    $this->connection->insert('user_library_access', ['user_id' => $user['id'], 'library_id' => $this->manifest['library']['id']]);
                }
                return;
            }
            if ($target === 'playlist') {
                $this->connection->delete('playlist_collaborators', ['user_id' => $user['id'], 'playlist_id' => $this->manifest['playlist']['id']]);
                if ($grant) {
                    $identity = $this->identity();
                    $this->manifest['collaborators'][] = $identity;
                    $this->save();
                    $this->connection->insert('playlist_collaborators', ['id' => $identity['id'], 'user_id' => $user['id'], 'playlist_id' => $this->manifest['playlist']['id'], 'role' => 'editor', 'created_at' => $this->now(), 'updated_at' => $this->now()]);
                }
                return;
            }
            throw new InvalidArgumentException('Unknown authority target.');
        });
        return ['target' => $target, 'userId' => $user['id'], 'granted' => $grant, 'commitStartEpochMs' => $start, 'commitEndEpochMs' => microtime(true) * 1000];
    }

    /**
     * Pauses the live projector by holding its advisory lock as a transaction lock on a dedicated
     * connection whose transaction stays open until the release. The pooler runs in transaction
     * mode and pins a backend only for a transaction, so a session lock and its unlock could land on
     * different backends and leave the lock on a pooled one.
     *
     * @return array<string, mixed>
     */
    private function projector(bool $hold): array
    {
        if ($hold && $this->projectorPause === null) {
            $pause = DriverManager::getConnection($this->connection->getParams());
            try {
                $pause->beginTransaction();
                $pause->executeQuery("SELECT pg_advisory_xact_lock(hashtextextended('baander.query-change-projector', 0))")->free();
            } catch (Throwable $error) {
                $pause->close();
                throw $error;
            }
            $this->projectorPause = $pause;
        } elseif (!$hold) {
            $this->releaseProjector();
        }
        return ['held' => $this->projectorPause !== null, 'pid' => getmypid()];
    }

    /** Ends the projector pause: the rollback drops the transaction lock, then the connection closes. */
    private function releaseProjector(): void
    {
        $pause = $this->projectorPause;
        $this->projectorPause = null;
        if ($pause === null) {
            return;
        }
        try {
            if ($pause->isTransactionActive()) {
                $pause->rollBack();
            }
        } finally {
            $pause->close();
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function sample(): array
    {
        $scopes = [...$this->userIds(), $this->manifest['observer']['id'], $this->manifest['library']['id'], $this->manifest['playlist']['id']];
        return [
            'pid' => getmypid(), 'globalInbox' => $this->connection->fetchAssociative('SELECT count(*)::int AS count, coalesce(extract(epoch FROM (clock_timestamp() - min(created_at))), 0)::float AS "oldestAgeSeconds" FROM query_change_inbox'),
            'scopedInbox' => $this->connection->fetchAssociative('SELECT count(*)::int AS count, coalesce(extract(epoch FROM (clock_timestamp() - min(created_at))), 0)::float AS "oldestAgeSeconds" FROM query_change_inbox WHERE scope_id IN (?)', [$scopes], [ArrayParameterType::STRING]),
            'revisions' => $this->connection->fetchAllAssociative('SELECT family, scope_kind, scope_id, revision FROM query_scope_revision WHERE scope_id IN (?) ORDER BY family, scope_kind, scope_id', [$scopes], [ArrayParameterType::STRING]),
            'catalog' => ['albums' => (int) $this->connection->fetchOne('SELECT count(*) FROM albums WHERE library_id = ?', [$this->manifest['library']['id']]), 'songs' => (int) $this->connection->fetchOne('SELECT count(*) FROM songs s JOIN albums a ON a.id = s.album_id WHERE a.library_id = ?', [$this->manifest['library']['id']])],
            'ownedUsers' => (int) $this->connection->fetchOne('SELECT count(*) FROM users WHERE id IN (?)', [[...$this->userIds(), $this->manifest['observer']['id']]], [ArrayParameterType::STRING]),
            'ownedAccessTokens' => (int) $this->connection->fetchOne('SELECT count(*) FROM oauth_access_tokens WHERE user_id IN (?)', [[...$this->userIds(), $this->manifest['observer']['id']]], [ArrayParameterType::STRING]),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function cleanup(int $waitMs): array
    {
        if ($waitMs < 0 || $waitMs > 30_000) {
            throw new InvalidArgumentException('Cleanup waitMs must be between zero and 30000.');
        }
        $deadline = microtime(true) + $waitMs / 1000;
        $this->projector(false);
        if (isset($this->manifest['scan'])) {
            do {
                $scan = $this->scan->status($this->manifest, $this->save(...));
                if ($scan['drained']) {
                    break;
                }
                if (microtime(true) < $deadline) {
                    usleep((int) (min(.25, max(0, $deadline - microtime(true))) * 1_000_000));
                }
            } while (microtime(true) < $deadline);
            if (!$scan['drained']) {
                return ['complete' => false, 'manifestRetained' => true, 'scan' => $scan];
            }
        }
        $ids = [...$this->userIds(), $this->manifest['observer']['id'], ...array_column($this->manifest['partyUsers'] ?? [], 'id')];
        $party = $this->cleanupParty($ids, $deadline);
        if ($party !== null) {
            return $party;
        }
        $this->manifest['accessTokenIds'] = $this->connection->fetchFirstColumn('SELECT id FROM oauth_access_tokens WHERE user_id IN (?)', [$ids], [ArrayParameterType::STRING]);
        $this->manifest['refreshTokenIds'] = $this->connection->fetchFirstColumn('SELECT r.id FROM oauth_refresh_tokens r JOIN oauth_access_tokens a ON a.id = r.access_token_id WHERE a.user_id IN (?)', [$ids], [ArrayParameterType::STRING]);
        $this->save();
        $this->connection->transactional(function () use ($ids): void {
            if (isset($this->manifest['scan'])) {
                $this->scan->deleteTerminalRows($this->manifest);
            }
            $this->connection->delete('job_monitors', ['id' => $this->manifest['job']['id']]);
            $this->connection->delete('playlists', ['id' => $this->manifest['playlist']['id']]);
            $this->connection->delete('libraries', ['id' => $this->manifest['library']['id']]);
            // All user-owned auth tokens and data have explicit cascading user FKs.
            $this->connection->executeStatement('DELETE FROM users WHERE id IN (?)', [$ids], [ArrayParameterType::STRING]);
        });
        do {
            $sample = $this->sample();
            if ((int) $sample['scopedInbox']['count'] === 0) {
                break;
            }
            if (microtime(true) < $deadline) {
                usleep((int) (min(.25, max(0, $deadline - microtime(true))) * 1_000_000));
            }
        } while (microtime(true) < $deadline);
        $survivors = (int) $this->connection->fetchOne('SELECT count(*) FROM users WHERE id IN (?)', [$ids], [ArrayParameterType::STRING]);
        foreach (['libraries' => 'library', 'playlists' => 'playlist', 'job_monitors' => 'job'] as $table => $key) {
            $survivors += (int) $this->connection->fetchOne("SELECT count(*) FROM $table WHERE id = ?", [$this->manifest[$key]['id']]);
        }
        if ($survivors !== 0 || (int) $sample['scopedInbox']['count'] !== 0) {
            return ['complete' => false, 'survivors' => $survivors, 'sample' => $sample, 'manifestRetained' => true];
        }
        if (isset($this->manifest['scan'])) {
            $this->scan->removeFiles($this->manifest);
        }
        foreach ($this->manifest['audioVariants'] ?? [] as $source) {
            if (is_file($source['path']) && !unlink($source['path'])) {
                throw new RuntimeException('Cannot remove owned fixture duration variant.');
            }
        }
        if (is_file($this->manifest['song']['path'])) {
            if (!unlink($this->manifest['song']['path'])) {
                throw new RuntimeException('Cannot remove owned WAV; ownership manifest retained.');
            }
        }
        $mediaDirectory = $this->manifest['library']['path'];
        if ($mediaDirectory !== $this->manifest['directory'] && is_dir($mediaDirectory) && !rmdir($mediaDirectory)) {
            throw new RuntimeException('Owned media leaf is not removable; ownership manifest retained.');
        }
        unlink($this->manifest['directory'] . '/manifest.json');
        rmdir($this->manifest['directory']);
        return ['complete' => true, 'survivors' => 0, 'sample' => $sample, 'manifestRetained' => false];
    }

    /**
     * Gives the run's users the display names a party shows, and takes the hosting permission from
     * those marked `mayHost: false`. A name carries the run's suffix, so the invite search finds the
     * run's account and no other.
     *
     * @param array<array-key, mixed> $people
     * @return array<string, mixed>
     */
    private function partyPeople(array $people): array
    {
        $named = [];
        $this->connection->transactional(function () use ($people, &$named): void {
            foreach ($people as $person) {
                $user = $this->partyUser($person['index'] ?? null);
                $name = trim((string) ($person['name'] ?? ''));
                if ($name === '' || mb_strlen($name) > 200) {
                    throw new InvalidArgumentException('A party person needs a name of 1 to 200 characters.');
                }
                $displayName = $name . ' ' . substr($this->manifest['run'], -6);
                $this->connection->update('users', ['name' => $displayName, 'updated_at' => $this->now()], ['id' => $user['id']]);
                if (array_key_exists('mayHost', $person)) {
                    $this->connection->executeStatement(<<<'SQL'
                        INSERT INTO user_settings (user_id, key, value, updated_at) VALUES (:user, 'party.may_host', :value, clock_timestamp())
                        ON CONFLICT (user_id, key) DO UPDATE SET value = EXCLUDED.value, updated_at = EXCLUDED.updated_at
                        SQL, ['user' => $user['id'], 'value' => json_encode($person['mayHost'] === true)]);
                }
                $named[] = ['index' => $person['index'], 'id' => $user['id'], 'publicId' => $user['publicId'], 'email' => $user['email'], 'name' => $displayName];
            }
        });

        return ['people' => $named];
    }

    /** @return array{id: string, publicId: string, email: string} */
    private function partyUser(mixed $index): array
    {
        if ($index === 'observer') {
            return $this->manifest['observer'];
        }
        if (!is_int($index) || !isset($this->manifest['users'][$index])) {
            throw new InvalidArgumentException('Unknown owned user.');
        }

        return $this->manifest['users'][$index];
    }

    /**
     * Sets the system's party settings for the run and keeps what each held before, which cleanup
     * and `restore: true` put back. The settings are system-wide, so a run that changes them must
     * not share the preview with another party check.
     *
     * @param array<array-key, mixed> $settings
     * @return array<string, mixed>
     */
    private function partySettings(array $settings): array
    {
        $keys = ['party.enabled', 'party.max_members', 'party.max_concurrent', 'party.max_transcode_slots'];
        if (($settings['restore'] ?? false) === true) {
            $this->restorePartySettings();

            return ['restored' => true];
        }
        foreach ($settings as $key => $value) {
            if (!in_array($key, $keys, true) || !(is_bool($value) || is_int($value))) {
                throw new InvalidArgumentException('Unknown party setting or value.');
            }
            if (!isset($this->manifest['partySettings'][$key])) {
                $stored = $this->connection->fetchOne('SELECT value::text FROM system_settings WHERE key = ?', [$key]);
                $this->manifest['partySettings'][$key] = ['present' => $stored !== false, 'json' => $stored === false ? null : $stored];
                $this->save();
            }
            $this->connection->executeStatement(<<<'SQL'
                INSERT INTO system_settings (key, value, updated_at) VALUES (:key, :value, clock_timestamp())
                ON CONFLICT (key) DO UPDATE SET value = EXCLUDED.value, updated_at = EXCLUDED.updated_at
                SQL, ['key' => $key, 'value' => json_encode($value, JSON_THROW_ON_ERROR)]);
        }

        return ['settings' => $settings];
    }

    private function restorePartySettings(): void
    {
        foreach ($this->manifest['partySettings'] ?? [] as $key => $original) {
            if ($original['present']) {
                $this->connection->executeStatement(
                    'UPDATE system_settings SET value = :value, updated_at = clock_timestamp() WHERE key = :key',
                    ['key' => $key, 'value' => $original['json']],
                );
            } else {
                $this->connection->delete('system_settings', ['key' => $key]);
            }
        }
        unset($this->manifest['partySettings']);
        $this->save();
    }

    /**
     * Generates a movie and a series of episodes, each with its own library, for watch parties.
     * Codec `h264` plays as the original file; `mpeg4` needs an encode. Only the users in
     * `access` see the libraries; everyone else plays them through a party.
     *
     * @param array<string, mixed> $command
     * @return array<string, mixed>
     */
    private function partyMedia(array $command): array
    {
        if (isset($this->manifest['partyMedia'])) {
            throw new InvalidArgumentException('Party media may be created once per run.');
        }
        $movieSeconds = (int) ($command['movieSeconds'] ?? 0);
        $episodeSeconds = array_values(array_map(intval(...), (array) ($command['episodeSeconds'] ?? [])));
        $codec = $command['codec'] ?? 'h264';
        $access = array_map($this->partyUser(...), (array) ($command['access'] ?? [0]));
        foreach ([$movieSeconds, ...$episodeSeconds] as $seconds) {
            if ($seconds < 0 || $seconds > 1800) {
                throw new InvalidArgumentException('Party media lasts 1 to 1800 seconds.');
            }
        }
        if (!in_array($codec, ['h264', 'mpeg4'], true) || ($movieSeconds === 0 && $episodeSeconds === [])) {
            throw new InvalidArgumentException('Party media needs a known codec and a movie or episodes.');
        }
        $directory = $this->manifest['mediaDirectory'] . '/party';
        $media = ['directory' => $directory, 'libraries' => [], 'videos' => [], 'movie' => null, 'series' => null, 'episodes' => []];
        if ($movieSeconds > 0) {
            $media['libraries']['movie'] = $this->identity() + ['type' => 'movie', 'path' => $directory . '/movies'];
            $media['movie'] = $this->identity() + ['title' => 'Party movie ' . $this->manifest['run'], 'seconds' => $movieSeconds, 'placement' => $this->identity(), 'video' => $this->identity() + ['path' => $directory . '/movies/party-movie.mp4']];
        }
        if ($episodeSeconds !== []) {
            $media['libraries']['tv_show'] = $this->identity() + ['type' => 'tv_show', 'path' => $directory . '/tv'];
            $media['series'] = $this->identity() + ['name' => 'Party series ' . $this->manifest['run'], 'season' => $this->identity()];
            foreach ($episodeSeconds as $index => $seconds) {
                $relative = sprintf('Party/Season 1/Party.S01E%02d.mp4', $index + 1);
                $media['episodes'][] = $this->identity() + ['name' => 'Episode ' . ($index + 1), 'number' => $index + 1, 'seconds' => $seconds, 'relative' => $relative, 'placement' => $this->identity(), 'video' => $this->identity() + ['path' => $directory . '/tv/' . $relative]];
            }
        }
        // Save ownership before any file or row exists, so an interrupted run stays removable.
        $this->manifest['partyMedia'] = $media;
        $this->save();

        $videos = [];
        if ($media['movie'] !== null) {
            $videos[] = $this->partyVideo($media['movie']['video'], $movieSeconds, $codec) + $media['movie']['video'];
        }
        foreach ($media['episodes'] as $episode) {
            $videos[] = $this->partyVideo($episode['video'], $episode['seconds'], $codec) + $episode['video'];
        }
        $this->manifest['partyMedia']['videos'] = array_map(static fn (array $video): array => ['id' => $video['id'], 'path' => $video['path'], 'previewIdentity' => $video['previewIdentity']], $videos);
        $this->save();

        $this->connection->transactional(function () use ($media, $videos, $access): void {
            foreach ($media['libraries'] as $library) {
                $this->insert('libraries', $library, ['name' => 'Party ' . $library['type'] . ' ' . $this->manifest['run'], 'slug' => 'party-' . str_replace('_', '-', $library['type']) . '-' . $this->manifest['run'], 'path' => $library['path'], 'type' => $library['type']]);
                foreach ($access as $user) {
                    $this->connection->insert('user_library_access', ['user_id' => $user['id'], 'library_id' => $library['id']]);
                }
            }
            foreach ($videos as $video) {
                $this->insert('videos', $video, ['path' => $video['path'], 'hash' => $video['hash'], 'duration' => $video['seconds'], 'height' => $video['height'], 'width' => $video['width'], 'video_bitrate' => $video['bitrate'], 'framerate' => 24, 'probe' => $video['probe']]);
            }
            if ($media['movie'] !== null) {
                $movie = $media['movie'];
                $library = $media['libraries']['movie'];
                $this->insert('movies', $movie, ['library_id' => $library['id'], 'title' => $movie['title'], 'runtime' => max(1, intdiv($movie['seconds'], 60))]);
                $this->connection->insert('movie_video', ['id' => (string) new Uuid(), 'movie_id' => $movie['id'], 'video_id' => $movie['video']['id'], 'sort_order' => 0]);
                $this->partyPlacement($library, $movie['placement'], $movie['video'], 'party-movie.mp4', ['movie_id' => $movie['id']]);
            }
            if ($media['series'] !== null) {
                $series = $media['series'];
                $library = $media['libraries']['tv_show'];
                $this->insert('tv_series', $series, ['library_id' => $library['id'], 'folder_path' => 'Party', 'name' => $series['name'], 'matched_provider' => 'local', 'provider_id' => $series['id']]);
                $this->connection->insert('tv_seasons', ['id' => $series['season']['id'], 'public_id' => $series['season']['publicId'], 'series_id' => $series['id'], 'season_number' => 1]);
                foreach ($media['episodes'] as $episode) {
                    $this->connection->insert('tv_episodes', ['id' => $episode['id'], 'public_id' => $episode['publicId'], 'series_id' => $series['id'], 'season_id' => $series['season']['id'], 'episode_number' => $episode['number'], 'name' => $episode['name']]);
                    $this->partyPlacement($library, $episode['placement'], $episode['video'], $episode['relative'], ['series_id' => $series['id'], 'raw_parse' => json_encode(new EpisodeNameParser()->parse($episode['relative'])->jsonSerialize(), JSON_THROW_ON_ERROR)]);
                    $this->connection->insert('video_placement_episode', ['id' => (string) new Uuid(), 'placement_id' => $episode['placement']['id'], 'episode_id' => $episode['id'], 'sort_order' => 0]);
                }
            }
        });

        return [
            'movie' => $media['movie'] === null ? null : ['publicId' => $media['movie']['publicId'], 'title' => $media['movie']['title'], 'videoPublicId' => $media['movie']['video']['publicId'], 'seconds' => $movieSeconds],
            'series' => $media['series'] === null ? null : ['publicId' => $media['series']['publicId'], 'name' => $media['series']['name']],
            'episodes' => array_map(static fn (array $episode): array => ['publicId' => $episode['publicId'], 'name' => $episode['name'], 'videoPublicId' => $episode['video']['publicId'], 'seconds' => $episode['seconds']], $media['episodes']),
            'libraries' => array_map(static fn (array $library): array => ['id' => $library['id'], 'publicId' => $library['publicId'], 'type' => $library['type']], array_values($media['libraries'])),
        ];
    }

    /**
     * @param array{id: string, publicId: string, path: string} $video
     * @return array<string, mixed>
     */
    private function partyVideo(array $video, int $seconds, string $codec): array
    {
        $path = $video['path'];
        if (!is_dir(dirname($path)) && !mkdir(dirname($path), 0755, true)) {
            throw new RuntimeException('Cannot create the party media directory.');
        }
        new Process([
            '/usr/bin/ffmpeg', '-nostdin', '-v', 'error', '-y', '-filter_threads', '1',
            '-f', 'lavfi', '-i', 'testsrc2=size=320x180:rate=24',
            '-f', 'lavfi', '-i', 'anullsrc=r=48000:cl=stereo', '-t', (string) $seconds,
            '-c:v', $codec === 'mpeg4' ? 'mpeg4' : 'libx264', '-threads', '1',
            ...($codec === 'mpeg4' ? [] : ['-preset', 'ultrafast']),
            '-pix_fmt', 'yuv420p', '-g', '24', '-c:a', 'aac', '-movflags', '+faststart',
            // The title makes every file's bytes, and so its hash, which videos keep unique, its own.
            '-metadata', 'title=' . $this->manifest['run'] . ' ' . $video['publicId'],
            $path,
        ], timeout: 300)->mustRun();
        if (!chmod($path, 0644)) {
            throw new RuntimeException('Cannot publish the party video to source workers.');
        }
        $probe = new Process(['/usr/bin/ffprobe', '-v', 'error', '-show_format', '-show_streams', '-show_chapters', '-of', 'json', $path], timeout: 30);
        $probe->mustRun();
        $metadata = VideoProbeResult::fromProbeOutput(json_decode($probe->getOutput(), true, flags: JSON_THROW_ON_ERROR));
        $hash = hash_file('xxh3', $path) ?: throw new RuntimeException('Cannot hash the party video.');

        return [
            'seconds' => $seconds, 'hash' => $hash, 'size' => (int) filesize($path), 'modifiedAt' => (int) filemtime($path),
            'height' => $metadata->height, 'width' => $metadata->width, 'bitrate' => $metadata->videoBitrate,
            'probe' => json_encode($metadata, JSON_THROW_ON_ERROR),
            'previewIdentity' => VideoTimelinePreview::cacheIdentity(new VideoSourceMetadata(
                videoId: Uuid::fromString($video['id']), publicId: $video['publicId'], filePath: $path,
                filename: basename($path), size: (int) filesize($path), mimeType: 'video/mp4', hash: $hash,
                containerFormat: $metadata->containerFormat, videoCodec: $metadata->videoCodec,
                videoStreamIndex: $metadata->videoStreamIndex, audioStreams: [], width: $metadata->width,
                height: $metadata->height, framerate: $metadata->framerate, duration: $metadata->duration,
                containerStartTime: $metadata->containerStartTime, sourceTimestampOrigin: $metadata->sourceTimestampOrigin,
            )),
        ];
    }

    /**
     * @param array<string, mixed> $library
     * @param array{id: string, publicId: string} $placement
     * @param array<string, mixed> $video
     * @param array<string, mixed> $owner
     */
    private function partyPlacement(array $library, array $placement, array $video, string $relative, array $owner): void
    {
        $this->connection->insert('video_placements', ['id' => $placement['id'], 'public_id' => $placement['publicId'], 'library_id' => $library['id'], 'video_id' => $video['id'], 'relative_path' => $relative, 'raw_parse' => '[]', 'created_at' => $this->now(), ...$owner]);
        $this->connection->insert('library_file_index', ['id' => (string) new Uuid(), 'library_id' => $library['id'], 'path' => $video['path'], 'hash' => hash_file('xxh3', $video['path']), 'size' => (int) filesize($video['path']), 'extension' => 'mp4', 'modified_at' => (int) filemtime($video['path']), 'discovered_at' => $this->now()]);
    }

    /**
     * Takes an account a browser check created through the application, such as a guest account,
     * into the run, so cleanup deletes it with the run's users. Only an account whose name carries
     * the run's ID qualifies.
     *
     * @return array<string, mixed>
     */
    private function partyAdopt(string $name): array
    {
        if (!str_contains($name, $this->manifest['run'])) {
            throw new InvalidArgumentException('Only an account named for the run can join it.');
        }
        $user = $this->connection->fetchAssociative('SELECT id, public_id AS "publicId", guest FROM users WHERE name = ?', [$name]);
        if ($user === false) {
            throw new RuntimeException('No account has that name.');
        }
        $this->manifest['partyUsers'][] = ['id' => $user['id'], 'publicId' => $user['publicId']];
        $this->save();

        return ['id' => $user['id'], 'publicId' => $user['publicId'], 'guest' => (bool) $user['guest']];
    }

    /**
     * The party's timeline and the latest sync report each member stored, on the database clock.
     * A report renews the member's 60 s lease from the instant it arrived, so the lease expiry
     * dates the report.
     *
     * @return array<string, mixed>
     */
    private function partyReports(string $party): array
    {
        $session = $this->connection->fetchAssociative(<<<'SQL'
            SELECT s.id, s.public_id AS "party", s.kind, s.play_state AS "playState", s.anchor_position AS "anchorPosition",
                   extract(epoch FROM s.anchor_at) * 1000 AS "anchorAtMs", s.revision, s.state_deadline_kind AS "deadlineKind",
                   s.control_shared AS "controlShared", s.wait_for_everyone AS "waitForEveryone",
                   extract(epoch FROM s.ended_at) * 1000 AS "endedAtMs", i.public_id AS "currentItem", i.state AS "currentItemState",
                   h.public_id AS "host", extract(epoch FROM clock_timestamp()) * 1000 AS "nowMs"
            FROM party_sessions s
            LEFT JOIN party_items i ON i.id = s.current_item_id
            LEFT JOIN users h ON h.id = s.host_user_id
            WHERE s.public_id = ?
            SQL, [$party]);
        if ($session === false) {
            throw new RuntimeException('No party has that public ID.');
        }
        $members = $this->connection->fetchAllAssociative(<<<'SQL'
            SELECT u.id AS "userId", u.public_id AS "user", p.member_state AS "state", p.sync_health AS "health",
                   p.reported_position AS "position", p.reported_drift AS "drift",
                   extract(epoch FROM p.lease_expires_at) * 1000 AS "leaseExpiresAtMs",
                   extract(epoch FROM p.joined_at) * 1000 AS "joinedAtMs", p.follow_device AS "device",
                   p.item_loaded AS "loaded", p.left_reason AS "leftReason"
            FROM party_participants p JOIN users u ON u.id = p.user_id
            WHERE p.session_id = ?
            ORDER BY p.joined_at
            SQL, [$session['id']]);
        $owned = [...$this->userIds(), $this->manifest['observer']['id'], ...array_column($this->manifest['partyUsers'] ?? [], 'id')];
        if (array_intersect(array_column($members, 'userId'), $owned) === []) {
            throw new RuntimeException('The party has no member from this run.');
        }
        $number = static fn (mixed $value): ?float => $value === null ? null : (float) $value;

        return [
            'party' => $session['party'], 'kind' => $session['kind'], 'playState' => $session['playState'],
            'anchorPosition' => (float) $session['anchorPosition'], 'anchorAtMs' => $number($session['anchorAtMs']),
            'revision' => (int) $session['revision'], 'deadlineKind' => $session['deadlineKind'],
            'controlShared' => (bool) $session['controlShared'], 'waitForEveryone' => (bool) $session['waitForEveryone'],
            'endedAtMs' => $number($session['endedAtMs']), 'currentItem' => $session['currentItem'],
            'currentItemState' => $session['currentItemState'], 'host' => $session['host'], 'nowMs' => (float) $session['nowMs'],
            'members' => array_map(static fn (array $member): array => [
                'user' => $member['user'], 'state' => $member['state'], 'health' => $member['health'],
                'position' => $number($member['position']), 'drift' => $number($member['drift']),
                'leaseExpiresAtMs' => $number($member['leaseExpiresAtMs']), 'joinedAtMs' => (float) $member['joinedAtMs'],
                'device' => $member['device'], 'loaded' => (bool) $member['loaded'], 'leftReason' => $member['leftReason'],
            ], $members),
        ];
    }

    /**
     * Removes what the run's party checks left: every party a run user took part in, hosted or
     * was invited to, the generated party media with its encodes and timeline previews, and the
     * party settings the run changed. Null when it is done; the incomplete receipt otherwise.
     *
     * @param list<string> $ids
     * @return array<string, mixed>|null
     */
    private function cleanupParty(array $ids, float $deadline): ?array
    {
        if (!isset($this->manifest['partyMedia']) && !isset($this->manifest['partySettings']) && !isset($this->manifest['partyUsers'])) {
            $parties = (int) $this->connection->fetchOne('SELECT count(*) FROM party_participants WHERE user_id IN (?)', [$ids], [ArrayParameterType::STRING]);
            if ($parties === 0) {
                return null;
            }
        }
        $this->connection->executeStatement(<<<'SQL'
            DELETE FROM party_sessions WHERE id IN (
                SELECT id FROM party_sessions WHERE host_user_id IN (:ids)
                UNION SELECT session_id FROM party_participants WHERE user_id IN (:ids)
                UNION SELECT session_id FROM party_invitations WHERE user_id IN (:ids)
                UNION SELECT session_id FROM party_join_requests WHERE user_id IN (:ids)
            )
            SQL, ['ids' => $ids], ['ids' => ArrayParameterType::STRING]);
        $media = $this->manifest['partyMedia'] ?? null;
        if ($media !== null) {
            $videoIds = array_column($media['videos'], 'id');
            if ($videoIds !== []) {
                $this->connection->executeStatement(<<<'SQL'
                    UPDATE transcode_runtime_state r
                    SET desired = jsonb_set(r.desired, '{status}', '"cancelled"'::jsonb),
                        desired_revision = r.desired_revision + 1, updated_at = clock_timestamp()
                    FROM transcode_jobs j WHERE r.job_id = j.id AND j.video_id IN (:videos)
                    SQL, ['videos' => $videoIds], ['videos' => ArrayParameterType::STRING]);
                do {
                    $owners = (int) $this->connection->fetchOne(<<<'SQL'
                        SELECT count(*) FROM transcode_runtime_state r JOIN transcode_jobs j ON j.id = r.job_id
                        WHERE j.video_id IN (:videos) AND r.claim_token IS NOT NULL AND r.lease_expires_at > clock_timestamp()
                        SQL, ['videos' => $videoIds], ['videos' => ArrayParameterType::STRING]);
                    if ($owners === 0) {
                        break;
                    }
                    usleep(100_000);
                } while (microtime(true) < $deadline);
                if ($owners > 0) {
                    return ['complete' => false, 'manifestRetained' => true, 'ownedEncoders' => $owners];
                }
            }
            $this->connection->transactional(function () use ($media, $videoIds): void {
                $libraryIds = array_column($media['libraries'], 'id');
                if ($libraryIds !== []) {
                    $this->connection->executeStatement('DELETE FROM video_placements WHERE library_id IN (?)', [$libraryIds], [ArrayParameterType::STRING]);
                    $this->connection->executeStatement('DELETE FROM library_file_index WHERE library_id IN (?)', [$libraryIds], [ArrayParameterType::STRING]);
                }
                if ($media['movie'] !== null) {
                    $this->connection->delete('movies', ['id' => $media['movie']['id']]);
                }
                if ($media['series'] !== null) {
                    $this->connection->delete('tv_series', ['id' => $media['series']['id']]);
                }
                if ($videoIds !== []) {
                    $this->connection->executeStatement('DELETE FROM videos WHERE id IN (?)', [$videoIds], [ArrayParameterType::STRING]);
                }
                if ($libraryIds !== []) {
                    $this->connection->executeStatement('DELETE FROM libraries WHERE id IN (?)', [$libraryIds], [ArrayParameterType::STRING]);
                }
            });
            $convertRoot = rtrim((string) ($_SERVER['CONVERT_STORAGE_PATH'] ?? $_ENV['CONVERT_STORAGE_PATH'] ?? getenv('CONVERT_STORAGE_PATH')), '/');
            foreach ($media['videos'] as $video) {
                if ($convertRoot !== '' && Uuid::fromString($video['id'])->toString() === $video['id']) {
                    VideoTimelinePreview::removeCachedSource($convertRoot . '/timeline-previews', $video['previewIdentity']);
                    $this->removePartyTree($convertRoot . '/' . $video['id']);
                }
            }
            $this->removePartyTree($media['directory']);
            unset($this->manifest['partyMedia']);
            $this->save();
        }
        if (isset($this->manifest['partySettings'])) {
            $this->restorePartySettings();
        }

        return null;
    }

    private function removePartyTree(string $path): void
    {
        if (is_link($path)) {
            throw new RuntimeException('Refusing a linked party media directory.');
        }
        if (!is_dir($path)) {
            return;
        }
        foreach (new DirectoryIterator($path) as $entry) {
            if ($entry->isDot()) {
                continue;
            }
            if ($entry->isDir() && !$entry->isLink()) {
                $this->removePartyTree($entry->getPathname());
            } elseif (!unlink($entry->getPathname())) {
                throw new RuntimeException('Cannot remove an owned party file.');
            }
        }
        if (!rmdir($path)) {
            throw new RuntimeException('Cannot remove an owned party directory.');
        }
    }

    /**
     * @param list<array{id: string}> $recipients
     * @return list<array{id: string, count: int, title: string|null}>
     */
    private function notificationState(array $recipients): array
    {
        $result = [];
        foreach ($recipients as $user) {
            $result[] = ['id' => $user['id'], 'count' => (int) $this->connection->fetchOne('SELECT count(*) FROM notifications WHERE user_id = ? AND NOT is_read', [$user['id']]), 'title' => $this->connection->fetchOne('SELECT title FROM notifications WHERE user_id = ? ORDER BY created_at DESC LIMIT 1', [$user['id']]) ?: null];
        }
        return $result;
    }

    /** @return array{id: string, publicId: string} */
    private function identity(): array
    {
        return ['id' => (string) new Uuid(), 'publicId' => (string) new PublicId()];
    }

    /**
     * @param array{id: string, publicId: string} $identity
     * @param array<string, mixed> $data
     */
    private function insert(string $table, array $identity, array $data): void
    {
        $this->connection->insert($table, ['id' => $identity['id'], 'public_id' => $identity['publicId'], ...$data, 'created_at' => $this->now(), 'updated_at' => $this->now()]);
    }

    /** @param array{id: string, publicId: string} $identity */
    private function insertAlbum(array $identity, int $index): void
    {
        $this->insert('albums', $identity, ['library_id' => $this->manifest['library']['id'], 'title' => sprintf('Live album %05d', $index), 'type' => 'album', 'year' => 1950 + $index % 76]);
    }

    /** @param array{id: string, publicId: string} $identity */
    private function insertSong(array $identity, int $index, int $duration = 60): void
    {
        $source = $this->manifest['audioVariants'][$duration] ?? $this->manifest['song'];
        $this->insert('songs', $identity, [
            'album_id' => $this->manifest['album']['id'], 'title' => sprintf('Live song %05d', $index),
            'path' => $source['path'], 'hash' => $source['hash'], 'size' => filesize($source['path']),
            'mime_type' => 'audio/wav', 'length' => $duration, 'sample_rate' => 8000, 'channels' => 1,
            'bitrate' => 128_000, 'codec' => 'pcm_s16le', 'container_format' => 'wav', 'stream_index' => 0,
            'track' => $index + 1, 'disc' => 1,
        ]);
    }

    /** @return list<string> */
    private function userIds(): array
    {
        return array_column($this->manifest['users'], 'id');
    }

    private function now(): string
    {
        return (new DateTimeImmutable())->format('Y-m-d H:i:s.uP');
    }

    private function save(): void
    {
        $path = $this->manifest['directory'] . '/manifest.json';
        $json = json_encode($this->manifest, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT);
        if (file_put_contents($path . '.tmp', $json) !== strlen($json)
            || !chmod($path . '.tmp', 0600)
            || !rename($path . '.tmp', $path)) {
            throw new RuntimeException('Cannot persist private fixture ownership manifest.');
        }
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    (new Dotenv())->bootEnv(dirname(__DIR__, 3) . '/.env');
    $mediaStorage = $_SERVER['MEDIA_STORAGE_PATH'] ?? $_ENV['MEDIA_STORAGE_PATH'] ?? getenv('MEDIA_STORAGE_PATH');
    if (!is_string($mediaStorage) || !str_starts_with($mediaStorage, '/')) {
        throw new RuntimeException('Fixture requires an absolute configured MEDIA_STORAGE_PATH.');
    }
    $url = $_SERVER['DATABASE_URL'] ?? $_ENV['DATABASE_URL'] ?? getenv('DATABASE_URL');
    $connection = DriverManager::getConnection((new DsnParser(['postgresql' => 'pdo_pgsql', 'postgres' => 'pdo_pgsql']))->parse((string) $url));
    $connection->executeStatement("SET TIME ZONE 'UTC'");
    $redisUrl = $_SERVER['REDIS_URL'] ?? $_ENV['REDIS_URL'] ?? getenv('REDIS_URL');
    $fixture = new LiveCapacityFixture($connection, dirname(__DIR__, 3) . '/var/live-capacity', rtrim($mediaStorage, '/') . '/.live-capacity', new RedisClientFactory((string) $redisUrl));
    $emit = static function (array $value): void {
        fwrite(STDOUT, json_encode($value, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE) . "\n");
        fflush(STDOUT);
    };
    try {
        while (($line = fgets(STDIN)) !== false) {
            $command = [];
            try {
                $command = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
                $base = ['requestId' => $command['requestId'] ?? null, 'op' => $command['op'] ?? null, 'run' => $command['run'] ?? null];
                $receipt = $fixture->execute($command, static function (array $receipt) use ($emit, $base): void {
                    $emit([...$base, 'ok' => true, 'event' => 'batch', 'complete' => false, 'receipt' => $receipt]);
                });
                $emit([...$base, 'run' => $receipt['run'] ?? $base['run'], 'ok' => true, 'complete' => true, 'receipt' => $receipt]);
            } catch (Throwable $error) {
                $emit(['requestId' => $command['requestId'] ?? null, 'op' => $command['op'] ?? null, 'run' => $command['run'] ?? null, 'ok' => false, 'complete' => true, 'error' => $error->getMessage()]);
                // Failure must never leave the controlled projector pause active.
                $fixture->close();
                break;
            }
        }
    } finally {
        $fixture->close();
    }
}
