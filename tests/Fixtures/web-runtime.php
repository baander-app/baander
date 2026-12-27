<?php

declare(strict_types=1);

/*
 * Steps of the web-runtime suite (php scripts/test.php run web-runtime). Runs in the app
 * container, next to app:serve, against the real Swoole server on 127.0.0.1:9501.
 *
 *   prepare <listener-email>  a generated source track and library access for that listener
 *   mail     password-reset email for a user whose saved language is Danish
 *   stream   progressive streaming while a rendition is written; byte ranges once complete
 *   original the library's own file with its length and ranges, also while somebody who can write into
 *            the media folder keeps swapping it with a link to a file outside the library
 *   transfers  a library file of a film's size: what the workers hold for fast clients while the server's
 *            master process stands still, two requests sent at once on one connection, and how a client
 *            goes on after the workers were reloaded
 *   safari   Safari's opening requests against an in-progress rendition; prints the
 *            normalised answers for comparison with tests/Fixtures/WebRuntime/safari-in-progress.txt
 *   alert    the health alerts after a PostgreSQL outage: alert <stopped> <reloaded> <started>
 *            [wait], with the epoch seconds at which the script stopped PostgreSQL, reloaded
 *            the server's workers and started PostgreSQL again; "wait" first waits for the alerts
 */

use App\Auth\Domain\Model\OAuth\SignInGrant;
use App\Auth\Infrastructure\Doctrine\Entity\UserEntity;
use App\Catalog\Infrastructure\Doctrine\Entity\AlbumEntity;
use App\Catalog\Infrastructure\Doctrine\Entity\SongEntity;
use App\Kernel;
use App\Library\Infrastructure\Doctrine\Entity\LibraryEntity;
use App\Library\Infrastructure\Doctrine\Entity\UserLibraryAccessEntity;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Tests\Fixtures\Auth\AccessTokenTestKey;
use App\Tests\Fixtures\WebRuntime\HeldRendition;
use App\Tests\Fixtures\WebRuntime\HttpExchange;
use App\Tests\Fixtures\WebRuntime\StreamClient;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Dotenv\Dotenv;
use Symfony\Component\Process\Process;

$projectDir = dirname(__DIR__, 2);
require $projectDir . '/vendor/autoload.php';
(new Dotenv())->bootEnv($projectDir . '/.env');

const SERVER = 'http://127.0.0.1:9501';
const MAILPIT = 'http://mailpit:8025/api/v1';
const STATE_FILE = '/tmp/baander-web-runtime.json';
const SERVER_CONTROL = 'http://127.0.0.1:9200/api/server';
const SOURCE_PATH = 'web-runtime/track.flac';
const MAIL_USER = 'web-runtime-dansk@baander.app';
const STREAM_USER = 'web-runtime-admin@baander.app';
// The administrators the script creates: an admin and a super-admin.
const ADMINS = ['web-runtime-admin@baander.app', 'web-runtime-super-admin@baander.app'];
// translations/auth+intl-icu.da.yaml, password_reset_email.subject, with Bånder as {app}.
const DANISH_RESET_SUBJECT = 'Nulstil din adgangskode til Bånder';
const SAFARI_USER_AGENT = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.4 Safari/605.1.15';

function check(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

/** @return list<int> the processes that a process started */
function childrenOf(int $process): array
{
    preg_match_all('/\d+/', (string) file_get_contents("/proc/{$process}/task/{$process}/children"), $found);

    return array_map(intval(...), $found[0]);
}

/** @param list<int> $processes */
function privateMemory(array $processes): int
{
    return array_sum(array_map(
        static fn (int $process): int => preg_match('/^RssAnon:\s+(\d+) kB$/m', (string) file_get_contents("/proc/{$process}/status"), $found) === 1 ? 1024 * (int) $found[1] : 0,
        $processes,
    ));
}

/** @return array<string, mixed> */
function mailpit(string $path): array
{
    // The image switches PHP's URL wrappers off, so the request goes through cURL.
    $answer = new HttpExchange(MAILPIT . $path, ['Accept: application/json'])->complete();
    check($answer->status() === 200, sprintf('Mailpit answered %s with status %d.', $path, $answer->status()));

    return json_decode($answer->body, true, 512, JSON_THROW_ON_ERROR);
}

$mode = $argv[1] ?? '';
set_exception_handler(static function (Throwable $error) use ($mode): never {
    fwrite(STDERR, sprintf("web-runtime %s failed: %s\n  at %s:%d\n", $mode, $error->getMessage(), $error->getFile(), $error->getLine()));
    exit(1);
});
$kernel = new Kernel('prod', false);
$kernel->boot();
$manager = $kernel->getContainer()->get('doctrine')->getManager();
check($manager instanceof EntityManagerInterface, 'No entity manager.');
$sourceFile = $projectDir . '/storage/media/' . SOURCE_PATH;
$storageRoot = (string) getenv('CONVERT_STORAGE_PATH');
$streamClient = static fn (): StreamClient => new StreamClient(
    $manager,
    STREAM_USER,
    AccessTokenTestKey::of($kernel->getContainer()),
    SERVER . '/api/stream/track',
    SignInGrant::AuthorizationCode,
);
$track = static function (): string {
    $state = json_decode((string) file_get_contents(STATE_FILE), true, 512, JSON_THROW_ON_ERROR);

    return (string) $state['track'];
};

if ($mode === 'prepare') {
    $listenerEmail = $argv[2] ?? '';
    $listener = $manager->getRepository(UserEntity::class)->findOneBy(['email' => $listenerEmail]);
    if (!$listener instanceof UserEntity) {
        throw new RuntimeException('No stream listener ' . $listenerEmail);
    }
    check(is_dir(dirname($sourceFile)) || mkdir(dirname($sourceFile), 0755, true), 'Cannot create the library directory.');
    exec(sprintf(
        'ffmpeg -nostdin -hide_banner -loglevel error -y -f lavfi -i %s -ac 2 -ar 44100 -c:a flac %s 2>&1',
        escapeshellarg('sine=frequency=440:duration=5'),
        escapeshellarg($sourceFile),
    ), $output, $code);
    check($code === 0, 'ffmpeg could not generate the source: ' . implode("\n", $output));

    $library = new LibraryEntity('Web runtime', 'web-runtime', dirname($sourceFile), 'music', 'local');
    $album = new AlbumEntity(new PublicId(), $library, 'Web runtime album', 'album');
    $song = new SongEntity(new PublicId(), $album, 'Web runtime song', $sourceFile, (int) filesize($sourceFile), 'audio/flac');
    $membership = new UserLibraryAccessEntity($listener->getId(), $library, new DateTimeImmutable());
    foreach ([$library, $album, $song, $membership] as $entity) {
        $manager->persist($entity);
    }
    $manager->flush();
    file_put_contents(STATE_FILE, json_encode(['track' => $song->getPublicId()->toString()], JSON_THROW_ON_ERROR));
    echo "Prepared a generated FLAC track in a library.\n";
} elseif ($mode === 'mail') {
    $request = (new HttpExchange(
        SERVER . '/api/auth/password/reset-request',
        ['Content-Type: application/json', 'Accept: application/json'],
        'POST',
        json_encode(['email' => MAIL_USER], JSON_THROW_ON_ERROR),
    ))->complete();
    check($request->status() === 200, 'The reset request answered ' . $request->status() . ': ' . $request->body);

    // The email leaves at kernel.terminate, after the response.
    $messages = [];
    for ($attempt = 0; $attempt < 100 && $messages === []; ++$attempt) {
        usleep(200_000);
        $messages = array_values(array_filter(
            mailpit('/messages')['messages'] ?? [],
            static fn (array $message): bool => in_array(MAIL_USER, array_column($message['To'] ?? [], 'Address'), true),
        ));
    }
    $oneEmail = count($messages) === 1;
    $emailCount = count($messages);
    check($oneEmail, sprintf('Expected one email to %s, got %d.', MAIL_USER, $emailCount));
    $message = mailpit('/message/' . $messages[0]['ID']);
    check($message['Subject'] === DANISH_RESET_SUBJECT, sprintf('Expected the subject "%s", got "%s".', DANISH_RESET_SUBJECT, $message['Subject']));
    check(preg_match('/<html[^>]*\slang="da"/', (string) $message['HTML']) === 1, 'The email HTML is not marked lang="da".');
    echo "The password-reset email arrived in Danish.\n";
} elseif ($mode === 'stream') {
    $client = $streamClient();
    $id = $track();

    // In progress: the fixture owns the accepted generation and writes its partial file.
    $held = new HeldRendition($storageRoot, $id, $sourceFile, 'mp3', 64, $kernel->getContainer()->get('worker.media.audio_runtime'));
    $held->append(HeldRendition::bytes(16_384, 'first'));
    $received = static fn (HttpExchange $exchange): bool => strlen($exchange->body) >= strlen($held->written);
    $first = $client->open('id=' . $id . '&format=mp3&bitrate=64000');
    check($first->until($received), sprintf(
        'The in-progress rendition did not stream its first bytes (status %d, %d of %d bytes).',
        $first->status(), strlen($first->body), strlen($held->written),
    ));
    check($first->status() === 200, 'The in-progress rendition answered ' . $first->status());
    check($first->header('Accept-Ranges') === 'none', 'The in-progress rendition answered Accept-Ranges: ' . var_export($first->header('Accept-Ranges'), true));
    check($first->header('Content-Type') === 'audio/mpeg', 'The in-progress rendition answered Content-Type: ' . var_export($first->header('Content-Type'), true));
    $held->append(HeldRendition::bytes(16_384, 'second'));
    check($first->until($received), sprintf(
        'The body did not grow while the rendition was written (%d of %d bytes).',
        strlen($first->body), strlen($held->written),
    ));
    check(!$first->done, 'The response ended while the rendition was still being written.');
    $held->append(HeldRendition::bytes(8_192, 'third'));
    $held->complete();
    $first->complete();
    check($first->body === $held->written, sprintf(
        'The streamed body (%d bytes) differs from the rendition written (%d bytes).',
        strlen($first->body), strlen($held->written),
    ));
    echo "An in-progress rendition streamed with Accept-Ranges: none and grew as it was written.\n";

    $range = $client->open('id=' . $id . '&format=mp3&bitrate=64000', ['Range: bytes=100-199'])->complete();
    check($range->status() === 206, 'The complete rendition answered Range: bytes=100-199 with ' . $range->status());
    check(
        $range->header('Content-Range') === sprintf('bytes 100-199/%d', strlen($held->written)),
        'The complete rendition answered Content-Range: ' . var_export($range->header('Content-Range'), true),
    );
    check($range->body === substr($held->written, 100, 100), 'The range body differs from bytes 100-199 of the completed rendition.');
    echo "The server followed accepted growing output, then answered bytes=100-199 with 206.\n";
} elseif ($mode === 'original') {
    $client = $streamClient();
    $id = $track();
    $bytes = (string) file_get_contents($sourceFile);
    $whole = $client->open('id=' . $id)->complete();
    check($whole->status() === 200 && $whole->body === $bytes, sprintf('The original answered %d with %d of %d bytes.', $whole->status(), strlen($whole->body), strlen($bytes)));
    check($whole->header('Content-Length') === (string) strlen($bytes), 'The original answered Content-Length: ' . var_export($whole->header('Content-Length'), true));
    check($whole->header('Transfer-Encoding') === null, 'The original was sent in chunks.');
    $range = $client->open('id=' . $id, ['Range: bytes=100-199'])->complete();
    check($range->status() === 206 && $range->body === substr($bytes, 100, 100), 'The original answered Range: bytes=100-199 with ' . $range->status());
    check($range->header('Content-Range') === sprintf('bytes 100-199/%d', strlen($bytes)), 'The original answered Content-Range: ' . var_export($range->header('Content-Range'), true));

    $outside = dirname($sourceFile, 2) . '/outside-the-library';
    $staged = dirname($sourceFile) . '/.staged';
    file_put_contents($outside, str_repeat('not in the library ', 100));
    $swapper = pcntl_fork();
    if ($swapper === 0) {
        for (;;) {
            symlink('../outside-the-library', $staged);
            rename($staged, $sourceFile);
            file_put_contents($staged, $bytes);
            rename($staged, $sourceFile);
        }
    }
    $answers = ['the file' => 0, 'missing' => 0];
    try {
        for ($request = 0; $request < 400; ++$request) {
            $answer = $client->open('id=' . $id)->complete();
            $kind = match (true) {
                $answer->status() === 200 && $answer->body === $bytes => 'the file',
                in_array($answer->status(), [404, 409], true) => 'missing',
                default => null,
            };
            check($kind !== null, sprintf('A swapped original answered %d with %d bytes that begin "%s".', $answer->status(), strlen($answer->body), substr($answer->body, 0, 20)));
            ++$answers[$kind];
        }
    } finally {
        posix_kill($swapper, SIGKILL);
        pcntl_waitpid($swapper, $childStatus);
        array_map(static fn (string $path): bool => @unlink($path), [$staged, $sourceFile, $outside]);
        file_put_contents($sourceFile, $bytes);
    }
    check($answers['the file'] > 0 && $answers['missing'] > 0, 'The swap never met a request: ' . json_encode($answers, JSON_THROW_ON_ERROR));
    printf("The original keeps its length and ranges; while it was swapped, %d requests got the file, %d were refused and none got anything else.\n", $answers['the file'], $answers['missing']);
} elseif ($mode === 'transfers') {
    $client = $streamClient();
    $endpoint = SERVER . '/api/stream/track';
    $url = $endpoint . '?id=' . $track();
    /** @param list<string> $options */
    $download = static function (array $options) use ($client, $endpoint, $url): Process {
        [$authorization, $proof] = $client->proofHeaders('GET', $endpoint);
        $curl = new Process(['curl', '-sS', '--max-time', '60', '-o', '/dev/null', '-w', '%{http_code} %{size_download}', '-H', $authorization, '-H', $proof, ...$options, $url], timeout: 70);
        $curl->start();

        return $curl;
    };
    $song = (string) file_get_contents($sourceFile);
    $size = 1 << 30;
    $end = "the film's end";
    $film = fopen($sourceFile, 'r+b');
    try {
        ftruncate($film, $size - strlen($end));
        fseek($film, 0, SEEK_END);
        fwrite($film, $end);

        exec('pgrep -o -f "^php bin/console app:serve"', $found);
        $master = (int) ($found[0] ?? 0);
        [$manager] = childrenOf($master);
        $workers = childrenOf($manager);
        check($workers !== [], 'The delivery server has no workers.');

        $clients = array_map($download, array_fill(0, 6, []));
        usleep(300_000);
        $before = privateMemory($workers);
        // A thread of the master that waits for a sleeping disk leaves the workers alone like this.
        posix_kill($master, SIGSTOP);
        try {
            usleep(1_000_000);
            $held = privateMemory($workers) - $before;
        } finally {
            posix_kill($master, SIGCONT);
        }
        $heldMegabytes = intdiv(max(0, $held), 1_000_000);
        check($heldMegabytes < 32, sprintf('The workers read %d MB ahead for six clients while the master stood still.', $heldMegabytes));
        foreach ($clients as $curl) {
            $curl->wait();
            check($curl->getOutput() === '200 ' . $size, 'A fast client got ' . $curl->getOutput() . ' ' . $curl->getErrorOutput());
        }
        printf("Six fast clients got a film whole, and the workers held %d MB for them while the master stood still.\n", $heldMegabytes);

        $socket = stream_socket_client('tcp://127.0.0.1:9501', $errno, $error, 5);
        check($socket !== false, 'The server took no connection: ' . $error);
        stream_set_timeout($socket, 10);
        $part = 32 << 20;
        $path = substr($url, strlen(SERVER));
        $requests = implode("\r\n", [
            'GET ' . $path . ' HTTP/1.1', 'Host: 127.0.0.1:9501', ...$client->proofHeaders('GET', $endpoint), 'Range: bytes=0-' . ($part - 1), '',
            'GET /live HTTP/1.1', 'Host: 127.0.0.1:9501', 'Connection: close', '', '',
        ]);
        fwrite($socket, $requests);
        // By then the server waits for this client, and the short answer is due.
        usleep(500_000);
        $answers = (string) stream_get_contents($socket);
        fclose($socket);
        [$head, $body] = [...explode("\r\n\r\n", $answers, 2), ''];
        $expected = str_pad($song, $part, "\0");
        $second = substr($body, $part, 13);
        check(str_starts_with($head, 'HTTP/1.1 206 '), 'The first of two requests answered ' . $head);
        check(str_starts_with($body, $expected), 'Another answer lies inside the film.');
        check($second === 'HTTP/1.1 200 ', 'The film is followed by "' . $second . '".');
        echo "Two requests sent at once on one connection were answered one after the other.\n";

        $viewer = $download(['--limit-rate', '20M']);
        usleep(500_000);
        $reloadedAt = microtime(true);
        $reload = new HttpExchange(SERVER_CONTROL, [], 'PATCH')->complete();
        check($reload->status() < 300, 'The reload answered ' . $reload->status());
        $viewer->wait();
        $waited = microtime(true) - $reloadedAt;
        [$status, $got] = array_map(intval(...), explode(' ', $viewer->getOutput()));
        check(
            $status === 200 && $got > 0 && $got < $size && in_array($viewer->getExitCode(), [CURLE_PARTIAL_FILE, CURLE_RECV_ERROR], true),
            sprintf('The reload left a client with curl %d after %d bytes and %.1f seconds.', $viewer->getExitCode(), $got, $waited),
        );
        $rest = $download(['-r', $got . '-']);
        $rest->wait();
        check($rest->getOutput() === '206 ' . ($size - $got), 'After the reload, the rest answered ' . $rest->getOutput());
        $tail = $client->open('id=' . $track(), ['Range: bytes=-' . strlen($end)])->complete();
        check($tail->body === $end, 'The film ends with "' . $tail->body . '".');
        for ($attempt = 0; $attempt < 100 && array_intersect($workers, childrenOf($manager)) !== []; ++$attempt) {
            usleep(200_000);
        }
        check(array_intersect($workers, childrenOf($manager)) === [], 'The reloaded workers still run.');
        printf("A reload in the middle of a film closed its connection after %.1f seconds, and a range brought the rest.\n", $waited);
    } finally {
        fclose($film);
        file_put_contents($sourceFile, $song);
    }
} elseif ($mode === 'safari') {
    $client = $streamClient();
    $id = $track();
    $held = new HeldRendition($storageRoot, $id, $sourceFile, 'mp3', 96, $kernel->getContainer()->get('worker.media.audio_runtime'));
    $held->append(HeldRendition::bytes(98_304, 'safari'));
    $session = strtoupper((new Uuid())->toString());
    $transcript = [
        '# Answers to Safari\'s opening requests for an MP3 rendition that is still encoding.',
        '# Written by tests/Fixtures/web-runtime.php safari; dates and DPoP nonces are normalised.',
        '# Each request: GET /api/stream/track?format=mp3, User-Agent: Safari 17.4 (macOS), Accept: */*,',
        '# X-Playback-Session-Id: <one id per sequence>, DPoP-bound Authorization.',
        '',
    ];
    foreach (['bytes=0-1', 'bytes=0-65535'] as $byteRange) {
        // An in-progress answer streams until the encode ends, so stop at the first body byte.
        $exchange = $client->open('id=' . $id . '&format=mp3&bitrate=96000', [
            'User-Agent: ' . SAFARI_USER_AGENT,
            'Accept: */*',
            'Range: ' . $byteRange,
            'X-Playback-Session-Id: ' . $session,
        ], stopAfterBytes: 1);
        check(
            $exchange->until(static fn (HttpExchange $exchange): bool => $exchange->body !== '' || $exchange->done),
            'No answer to Range: ' . $byteRange,
        );
        $transcript[] = '> Range: ' . $byteRange;
        foreach ($exchange->headerLines as $line) {
            $transcript[] = '< ' . preg_replace(['/^(Date):.*/i', '/^(DPoP-Nonce):.*/i'], ['$1: <date>', '$1: <nonce>'], $line);
        }
        $transcript[] = '';
    }
    $held->complete();
    echo implode("\n", $transcript);
} elseif ($mode === 'alert') {
    $arguments = array_slice($argv ?? [], 2);
    $timestampArguments = array_slice($arguments, 0, 3);
    [$stoppedAt, $reloadedAt, $startedAt] = array_map(intval(...), array_pad($timestampArguments, 3, 0));
    $wait = ($arguments[3] ?? '') === 'wait';
    check($stoppedAt > 0 && $reloadedAt >= $stoppedAt && $startedAt >= $reloadedAt, 'Usage: alert <stopped> <reloaded> <started> [wait]');
    $interval = (int) getenv('HEALTH_MONITOR_INTERVAL_SECONDS');
    check($interval > 0, 'HEALTH_MONITOR_INTERVAL_SECONDS is not set.');
    $connection = $manager->getConnection();
    $alerts = static fn (): array => $connection->fetchAllAssociative(
        "SELECT u.email, n.title, n.body, n.reference_data FROM notifications n JOIN users u ON u.id = n.user_id
          WHERE n.event_type = 'admin.health_degraded' ORDER BY u.email, n.created_at",
    );
    $rows = $alerts();
    // Delivery saves one row per administrator, one after the other.
    $deadline = time() + 10 * $interval;
    while ($wait && count($rows) < count(ADMINS) && time() < $deadline) {
        sleep(1);
        $rows = $alerts();
    }

    $describe = static fn (array $row): string => sprintf('%s: "%s" %s', $row['email'], $row['title'], $row['reference_data']);
    check(
        array_column($rows, 'email') === ADMINS,
        sprintf("Expected one health alert for each of %s, got %d:\n%s", implode(', ', ADMINS), count($rows), implode("\n", array_map($describe, $rows))),
    );
    foreach ($rows as $row) {
        $reference = json_decode((string) $row['reference_data'], true, 512, JSON_THROW_ON_ERROR);
        check($reference === ['component' => 'postgresql'] && $row['title'] === 'postgresql health degraded', 'Not a PostgreSQL alert: ' . $describe($row));
        // Delivered after PostgreSQL returned, the alert names the outage window.
        check(
            preg_match('/^postgresql was unhealthy from (.+) until (.+)\. This alert could not be delivered during the outage\.$/', (string) $row['body'], $window) === 1,
            'The alert does not name the outage window: ' . $row['body'],
        );
        $from = (new DateTimeImmutable($window[1]))->getTimestamp();
        $until = (new DateTimeImmutable($window[2]))->getTimestamp();
        // An outage that began after the reload would mean the reload lost the owed alert.
        check($from >= $stoppedAt && $from <= $reloadedAt, sprintf(
            'The outage began at %s, not between the stop (%s) and the reload (%s).',
            $window[1], gmdate('H:i:s', $stoppedAt), gmdate('H:i:s', $reloadedAt),
        ));
        $endedInWindow = $until >= $startedAt && $until <= time();
        $postgresStart = gmdate('H:i:s', $startedAt);
        check($endedInWindow, sprintf(
            'The outage ended at %s, not between the start of PostgreSQL (%s) and now.',
            $window[2], $postgresStart,
        ));
    }
    echo sprintf("Each administrator has one PostgreSQL alert, naming the outage: %s\n", $rows[0]['body']);
} else {
    throw new RuntimeException('Unknown web runtime-test mode.');
}

$kernel->shutdown();
