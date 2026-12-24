#!/usr/bin/env php
<?php

declare(strict_types=1);

use App\Download\Domain\Model\DownloadEstimate;
use App\Download\Domain\Model\DownloadSelection;
use App\Download\Domain\Model\EstimateRequest;
use App\Download\Domain\Model\OfflineDownload;
use App\Download\Domain\Model\RateMode;
use App\Download\Domain\Model\SourcePin;
use App\Download\Infrastructure\Doctrine\DownloadEstimateRepository;
use App\Download\Infrastructure\Doctrine\OfflineDownloadRepository;
use App\Kernel;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Infrastructure\Redis\RedisClientFactory;
use App\Tests\Fixtures\Auth\SignedDpopProof;
use App\Tests\Fixtures\WebRuntime\HttpExchange;
use App\Transcode\Application\DTO\DownloadEncoder;
use App\Transcode\Application\DTO\VmafModel;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Tools\DsnParser;
use Symfony\Component\Dotenv\Dotenv;

/*
 * Measures live starts beside download work, inside a preview's app container:
 *
 *   live-start-latency.php <video slots> <results file> [--codec=<codec>] [--tier=<tier>] [--path=<title>] <phase>=<starts>...
 *
 * A start is what the web player does: sign until ready, then the master playlist, the video
 * playlist, its init section and the first segment. Each phase says what holds the video slots:
 *
 *   free      nothing
 *   beside    downloads on every slot but one
 *   download  downloads on every slot, so the start takes one back
 *   estimate  estimates on every slot, so the start takes one back
 *
 * `--path` names the title of the download work, a file on the media volume; without it, the fixture's own.
 *
 * Every start appends a JSON line with the milliseconds from the request to the first segment's last
 * byte, how long each request after the sign took, and the milliseconds from the pending runtime row to
 * its claim, and the phases' distributions end the output.
 * `download.slots` is 0 afterwards, and the fixture accounts, titles and rows stay in the preview.
 */
$root = dirname(__DIR__, 3);
require $root . '/vendor/autoload.php';
new Dotenv()->bootEnv($root . '/.env');
$env = static fn (string $key): string => rtrim((string) ($_SERVER[$key] ?? $_ENV[$key] ?? getenv($key)), '/');
$db = $env('DATABASE_URL')
    |> new DsnParser(['postgresql' => 'pdo_pgsql', 'postgres' => 'pdo_pgsql'])->parse(...)
    |> DriverManager::getConnection(...);

$argv = $_SERVER['argv'];
if (($argv[1] ?? '') === 'poll') {
    poll($db, $argv[2]);
}
require $root . '/tests/Fixtures/Playback/video-fixture.php';

$options = ['codec' => 'h264', 'tier' => 'source', 'path' => ''];
$arguments = [];
foreach (array_slice($argv, 1) as $argument) {
    if (preg_match('/\A--(codec|tier|path)=(.+)\z/', $argument, $option) === 1) {
        $options[$option[1]] = $option[2];
    } else {
        $arguments[] = $argument;
    }
}
if (!in_array($options['codec'], DownloadEncoder::CODECS, true)) {
    fwrite(STDERR, 'The codec is one of ' . implode(', ', DownloadEncoder::CODECS) . ".\n");
    exit(2);
}
$slots = (int) array_shift($arguments);
$results = (string) array_shift($arguments);
$phases = array_map(static fn (string $phase): array => explode('=', $phase, 2), $arguments);
const ADDRESS = 'http://127.0.0.1:9501';
/** DPoP proofs name the deployment's public origin, not the address the requests go to. */
define('ORIGIN', $env('BAANDER_DEV_ORIGIN'));
$log = static fn (string $line): int|false => fwrite(STDERR, date('H:i:s') . ' ' . $line . PHP_EOL);

$fixture = new PlaybackVideoFixture(
    $db,
    new LiveCapacityFixture($db, $root . '/var/playback-video', $env('MEDIA_STORAGE_PATH') . '/.playback-video', new RedisClientFactory($env('REDIS_URL'))),
    $root . '/var/playback-video',
    $env('MEDIA_STORAGE_PATH') . '/.playback-video',
    $env('CONVERT_STORAGE_PATH'),
);
$run = bin2hex(random_bytes(3));
$live = $fixture->execute(['op' => 'create', 'run' => 'latency-live-' . $run, 'delivery' => 'encoded', 'quality' => true]);

/** @return array{token: string, key: SignedDpopProof} */
$login = static function (array $user): array {
    $key = new SignedDpopProof();
    $headers = ['Accept: application/json', 'Content-Type: application/json'];
    $refused = new HttpExchange(ADDRESS . '/api/auth/refresh', ['DPoP: ' . $key->create('POST', ORIGIN . '/api/auth/refresh', 'no-access-token'), ...$headers], 'POST', json_encode(['refreshToken' => 'nonce-' . bin2hex(random_bytes(8))]))->complete(10);
    $nonce = $refused->header('DPoP-Nonce') ?? throw new RuntimeException('No DPoP nonce: HTTP ' . $refused->status());
    $response = new HttpExchange(ADDRESS . '/api/auth/login', ['DPoP: ' . $key->createWithNonce('POST', ORIGIN . '/api/auth/login', $nonce), ...$headers], 'POST', json_encode(['email' => $user['email'], 'password' => $user['password']]))->complete(10);
    if ($response->status() !== 200) {
        throw new RuntimeException('The sign-in failed: HTTP ' . $response->status());
    }

    return ['token' => json_decode($response->body, true)['data']['accessToken'], 'key' => $key];
};
$auth = $login($live['users'][0]);
$api = static function (string $method, string $target, ?array $payload = null) use (&$auth, $login, $live): HttpExchange {
    $target = str_starts_with($target, ORIGIN) ? substr($target, strlen(ORIGIN)) : $target;
    for ($attempt = 0; ; ++$attempt) {
        $response = new HttpExchange(ADDRESS . $target, [
            'Authorization: DPoP ' . $auth['token'],
            'DPoP: ' . $auth['key']->create($method, ORIGIN . parse_url($target, PHP_URL_PATH), $auth['token']),
            'Accept: */*',
            ...($payload === null ? [] : ['Content-Type: application/json']),
        ], $method, $payload === null ? null : json_encode($payload))->complete(30.0);
        if ($response->status() !== 401 || $attempt > 0) {
            return $response;
        }
        $auth = $login($live['users'][0]);
    }
};
$holders = static fn (string $kind): int => (int) $db->fetchOne('SELECT count(*) FROM media_slot_holders WHERE holder_kind = ? AND client_id IS NOT NULL', [$kind]);
$waitFor = static function (callable $condition, float $seconds, string $what): void {
    $deadline = microtime(true) + $seconds;
    while (!$condition()) {
        if (microtime(true) > $deadline) {
            throw new RuntimeException('Timed out waiting for ' . $what . '.');
        }
        usleep(100_000);
    }
};
$setting = static function (string $key, string $value) use ($root): void {
    exec(sprintf('php %s/bin/console app:settings:set %s %s --no-interaction 2>&1', $root, escapeshellarg($key), escapeshellarg($value)), $output, $code);
    if ($code !== 0) {
        throw new RuntimeException(implode(' ', array_slice($output, -3)));
    }
};
$endSessions = static function () use ($api): void {
    foreach (json_decode($api('GET', '/api/transcode/sessions/')->body, true)['data'] ?? [] as $session) {
        $api('DELETE', '/api/transcode/sessions/' . $session['publicId']);
    }
};

/** @return array{jobs: list<string>, readyMs?: float, firstPictureMs?: float, requestMs?: array<string, float>, segmentTries?: int, error?: string} */
$start = static function () use ($api, $live): array {
    $request = ['path' => '/api/transcode/' . $live['video']['publicId'] . '/master.m3u8', 'requestId' => Uuid::v4()->toString(), 'expiresInSeconds' => 3600];
    $resolve = static fn (string $base, string $uri): string => str_starts_with($uri, 'http') || str_starts_with($uri, '/') ? $uri : substr($base, 0, (int) strrpos((string) strtok($base, '?'), '/') + 1) . $uri;
    $uris = static fn (string $playlist): array => explode("\n", $playlist)
        |> (static fn (array $lines): array => array_map(trim(...), $lines))
        |> (static fn (array $lines): array => array_filter($lines, static fn (string $line): bool => $line !== '' && $line[0] !== '#'))
        |> array_values(...);
    $started = microtime(true);
    $jobs = [];
    while (true) {
        $state = json_decode($api('POST', '/api/stream/sign', $jobs === [] ? $request + ['qualityTier' => '720p'] : $request + ['refresh' => true, 'jobIds' => $jobs])->body, true);
        $jobs = $state['jobIds'] ?? $jobs;
        if (($state['url'] ?? null) !== null) {
            break;
        }
        if (microtime(true) - $started > 60) {
            return ['jobs' => $jobs, 'error' => 'not ready within 60 s'];
        }
        usleep(100_000);
    }
    $ready = microtime(true);
    $at = [$ready];
    $media = array_find($uris($api('GET', $state['url'])->body), static fn (string $uri): bool => str_contains($uri, '/tracks/video/'));
    $at[] = microtime(true);
    if ($media === null) {
        return ['jobs' => $jobs, 'error' => 'no video playlist'];
    }
    $media = $resolve($state['url'], $media);
    $playlist = $api('GET', $media)->body;
    $at[] = microtime(true);
    $segment = $uris($playlist)[0] ?? null;
    if ($segment === null || preg_match('/#EXT-X-MAP:URI="([^"]+)"/', $playlist, $map) !== 1) {
        return ['jobs' => $jobs, 'error' => 'no init section or segment'];
    }
    $init = $api('GET', $resolve($media, $map[1]));
    $at[] = microtime(true);
    $tries = 0;
    do {
        ++$tries;
        $first = $api('GET', $resolve($media, $segment));
    } while ($first->status() === 503 && microtime(true) - $started < 60);
    $at[] = microtime(true);
    $steps = array_combine(['master', 'playlist', 'init', 'segment'], array_map(static fn (float $from, float $to): float => round(($to - $from) * 1000, 1), array_slice($at, 0, -1), array_slice($at, 1)));
    $row = ['jobs' => $jobs, 'readyMs' => round(($ready - $started) * 1000, 1), 'firstPictureMs' => round((end($at) - $started) * 1000, 1), 'requestMs' => $steps, 'segmentTries' => $tries];

    return $init->status() === 200 && $first->status() === 200 && $first->body !== '' ? $row : ['jobs' => $jobs, 'error' => 'HTTP ' . $init->status() . ' and ' . $first->status()];
};

$claims = $results . '.claims';
$poller = proc_open([PHP_BINARY, __FILE__, 'poll', $claims], [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => STDERR], $pipes);
/** The milliseconds from a job's pending row to its claim, or null when the poller missed one of them. */
$claimMs = static function (array $jobs) use ($claims): ?float {
    $at = [];
    foreach (is_file($claims) ? file($claims, FILE_IGNORE_NEW_LINES) : [] as $line) {
        $event = json_decode($line, true);
        if (in_array($event['job'], $jobs, true)) {
            $at[$event['event']] ??= $event['at'];
        }
    }

    return isset($at['pending'], $at['claimed']) ? round(($at['claimed'] - $at['pending']) * 1000, 1) : null;
};

/** Queues the work of one kind: more than a phase finishes, so every slot it may take stays busy. */
$queue = static function (string $kind) use ($fixture, $db, $run, $options): void {
    static $title = null;
    $kernel = new Kernel('dev', false);
    $kernel->boot();
    $manager = $kernel->getContainer()->get('doctrine')->getManager();
    $title ??= $fixture->execute(['op' => 'create', 'run' => 'latency-work-' . $run, 'delivery' => 'encoded', 'quality' => true, 'departure' => true]);
    $path = $title['video']['path'];
    if ($options['path'] !== '' && fileinode($path) !== fileinode($options['path'])) {
        // The library finds the title through its file index, so the file goes where the index says.
        unlink($path);
        link($options['path'], $path) || throw new RuntimeException('The title could not be linked into the library: it has to be on the media volume.');
        clearstatcache();
    }
    $owner = Uuid::fromString($title['users'][0]['id']);
    $video = Uuid::fromString($title['video']['id']);
    $pin = new SourcePin((string) $db->fetchOne('SELECT hash FROM videos WHERE id = ?', [$title['video']['id']]), (int) filesize($path), (int) filemtime($path));
    $device = new PublicId();
    $db->insert('devices', ['id' => Uuid::v7()->toString(), 'public_id' => $device->toString(), 'user_id' => $owner->toString(), 'device_id' => Uuid::v4()->toString(), 'created_at' => gmdate('Y-m-d H:i:sP')]);
    foreach (range(1, 240) as $ignored) {
        if ($kind === 'estimate') {
            $request = new EstimateRequest($pin, DownloadSelection::converted($options['tier'], $options['codec'], RateMode::Quality, 3, [1]), VmafModel::Desktop->value);
            $key = 'latency:' . bin2hex(random_bytes(16));
            new DownloadEstimateRepository($manager)->add(DownloadEstimate::request($owner, $video, $key, $key . ':' . $request->model, $request));
        } else {
            new OfflineDownloadRepository($manager)->add(OfflineDownload::request($owner, $device, $video, DownloadSelection::converted($options['tier'], $options['codec'], RateMode::Quality, 3, [1]), $pin, Uuid::v4()->toString()));
        }
    }
};
$clear = static function () use ($db, $setting, $holders, $waitFor, $endSessions): void {
    $setting('download.slots', '0');
    $endSessions();
    foreach (['offline_downloads', 'download_estimates'] as $table) {
        $db->executeStatement("DELETE FROM $table WHERE user_id IN (SELECT id FROM users WHERE email LIKE 'live-latency-work-%')");
    }
    $waitFor(static fn (): bool => $holders('video') === 0 && $holders('download') === 0, 120, 'idle slots');
};
/** What runs: the preparing rows whose command is an encode, not only a child that starts. */
$working = static fn (string $kind): int => (int) $db->fetchOne($kind === 'estimate'
    ? "SELECT count(*) FROM download_estimates WHERE state = 'running' AND progress_percent > 0"
    : "SELECT count(*) FROM offline_downloads WHERE state = 'preparing' AND (stage IN ('audio', 'video') OR (stage = 'sampling' AND progress_percent > 0))");

$times = [];
try {
    foreach ($phases as $index => [$phase, $starts]) {
        $clear();
        $busy = match ($phase) {
            'free' => 0,
            'beside' => $slots - 1,
            'download', 'estimate' => $slots,
            default => throw new InvalidArgumentException('Unknown phase: ' . $phase),
        };
        if ($busy > 0) {
            $queue($phase === 'estimate' ? 'estimate' : 'download');
            $setting('download.slots', (string) $busy);
        }
        for ($number = 1; $number <= (int) $starts; ++$number) {
            $waitFor(static fn (): bool => $holders('video') === 0 && $holders('download') === $busy && ($busy === 0 || $working($phase) >= $busy), 1200, 'the phase\'s work');
            usleep($busy === 0 ? 1_000_000 : 0);
            $result = $start();
            usleep(300_000);
            $row = ['phase' => $phase, 'part' => $index + 1, 'codec' => $options['codec'], 'tier' => $options['tier'], 'number' => $number, 'claimMs' => $claimMs($result['jobs']), ...array_diff_key($result, ['jobs' => true])];
            file_put_contents($results, json_encode($row, JSON_THROW_ON_ERROR) . PHP_EOL, FILE_APPEND);
            $log(json_encode($row, JSON_THROW_ON_ERROR));
            foreach (['firstPictureMs', 'claimMs'] as $measure) {
                if (isset($row[$measure])) {
                    $times[($index + 1) . ' ' . $phase][$measure][] = $row[$measure];
                }
            }
            $endSessions();
        }
    }
} finally {
    $clear();
    proc_terminate($poller);
    proc_close($poller);
}
foreach ($times as $phase => $measures) {
    foreach ($measures as $measure => $values) {
        sort($values);
        $count = count($values);
        $mean = array_sum($values) / $count;
        $deviation = sqrt(array_sum(array_map(static fn (float $value): float => ($value - $mean) ** 2, $values)) / max(1, $count - 1));
        $at = static fn (float $share): float => $values[(int) min($count - 1, max(0, ceil($share * $count) - 1))];
        printf("%-12s %-14s n %d  p50 %.0f  p95 %.0f  max %.0f  sd %.0f ms\n", $phase, $measure, $count, $at(0.5), $at(0.95), $at(1.0), $deviation);
    }
}

/** Appends the first sighting of each job's pending runtime row and of its claim, on the database's clock, every 10 ms. */
function poll(Connection $db, string $file): never
{
    $seen = [];
    while (true) {
        $rows = $db->fetchAllAssociative("SELECT j.public_id, r.claim_token IS NOT NULL AS claimed, extract(epoch FROM clock_timestamp()) AS now FROM transcode_runtime_state r JOIN transcode_jobs j ON j.id = r.job_id WHERE r.outcome IN ('pending', 'accepted', 'ready')");
        foreach ($rows as $row) {
            foreach (['pending', ...($row['claimed'] ? ['claimed'] : [])] as $event) {
                if (!isset($seen[$row['public_id']][$event])) {
                    $seen[$row['public_id']][$event] = true;
                    file_put_contents($file, json_encode(['job' => $row['public_id'], 'event' => $event, 'at' => (float) $row['now']]) . PHP_EOL, FILE_APPEND);
                }
            }
        }
        usleep(10_000);
    }
}
