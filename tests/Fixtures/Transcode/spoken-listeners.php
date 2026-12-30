<?php

declare(strict_types=1);

/*
 * Child process of AudioRenditionWaitTest: more requests for the copies of a book's files than the web
 * worker's database pools hold instances, and one that plays a conversion while it is written, each in a
 * coroutine of its own, as in a web worker. While they wait, another request reads the member's profile.
 * Then the media worker finishes its work.
 *
 * Arguments: the directory of the kernel, the path of the member's DPoP private key (PEM), the access
 * token and the member's ID. The last file of the book is converted, the others are copied. Prints the
 * answers of CoroutineRequests as JSON, by path without its query, followed by the file's public ID.
 */

use App\Media\Application\DTO\SpokenFile;
use App\Shared\Domain\Model\Uuid;
use App\Tests\Fixtures\Transcode\CoroutineRequests;
use App\Tests\Fixtures\Transcode\SpokenListenersKernel;
use App\Transcode\Application\DTO\AudioRenditionClaim;
use App\Transcode\Application\DTO\MediaWorkerIdentity;
use App\Transcode\Application\Port\AudioRenditionFormat;
use App\Transcode\Application\Port\AudioRenditionPortInterface;
use App\Transcode\Application\Port\AudioRenditionRuntimePort;
use App\Transcode\Application\Port\StreamAuthPortInterface;
use Swoole\Coroutine;
use Symfony\Component\Dotenv\Dotenv;

require dirname(__DIR__, 3) . '/vendor/autoload.php';

$_SERVER['APP_ENV'] = $_ENV['APP_ENV'] = 'test';
new Dotenv()->bootEnv(dirname(__DIR__, 3) . '/.env');

[, $directory, $keyPath, $token, $member] = array_map(strval(...), $_SERVER['argv']);
$kernel = new SpokenListenersKernel($directory, (string) getenv('OUTBOX_TEST_DATABASE_URL'));
$kernel->boot();
$container = $kernel->getContainer();
$requests = new CoroutineRequests($container, $keyPath, $token);
$renditions = $container->get('test.' . AudioRenditionPortInterface::class);
$signatures = $container->get('test.' . StreamAuthPortInterface::class);
$runtime = $container->get('worker.media.audio_runtime');
if (!$renditions instanceof AudioRenditionPortInterface || !$signatures instanceof StreamAuthPortInterface || !$runtime instanceof AudioRenditionRuntimePort) {
    throw new LogicException('The kernel does not expose the services of the test.');
}
$copied = SpokenListenersKernel::book($directory)->files;
$converted = array_pop($copied);
$url = static function (SpokenFile $file, string $rendition) use ($signatures, $member): string {
    $signed = $signatures->signUrl('/api/stream/original/spoken?id=' . $file->publicId->toString() . '&owner=' . $member . '&' . $rendition)['url'];

    return parse_url($signed, PHP_URL_PATH) . '?' . parse_url($signed, PHP_URL_QUERY);
};

/** A worker that keeps its lease for as long as the test takes, and has written the first bytes. */
$start = static function (string $trackKey) use ($runtime): AudioRenditionClaim {
    $queued = array_find($runtime->pending(), static fn ($row): bool => $row->input->trackKey === $trackKey);
    $claim = $runtime->claim($queued->key, new MediaWorkerIdentity('baander.app:workers', str_repeat('a', 32), 'media', 1), 3600);
    $final = $claim->runtime->generationDirectory() . '/' . $claim->runtime->input->sourceSignature;
    mkdir(dirname($final), 0700, true);
    $runtime->start($claim, $final . '.part', $final);
    file_put_contents($final . '.part', 'first ');

    return $claim;
};
$finish = static function (AudioRenditionClaim $claim) use ($runtime): void {
    $final = $claim->runtime->generationDirectory() . '/' . $claim->runtime->input->sourceSignature;
    file_put_contents($final . '.part', 'last', FILE_APPEND);
    $runtime->withOwnership($claim, static function () use ($runtime, $claim, $final): void {
        rename($final . '.part', $final);
        $runtime->complete($claim);
    });
};

Coroutine\run(static function () use ($requests, $renditions, $copied, $converted, $member, $url, $start, $finish): void {
    $requests->warmUp('/api/auth/me', $url($converted, 'mode=original'));
    $requests->run(static function () use ($requests, $renditions, $copied, $converted, $member, $url, $start, $finish): void {
        foreach ($copied as $file) {
            $renditions->prepareCopy($file->publicId->toString(), $file->path, (string) $file->sourceHash, 0, AudioRenditionFormat::Mp3);
            $requests->run(static fn () => $requests->get($url($file, 'mode=copy')));
        }
        $renditions->prepare(Uuid::fromString($member), $converted->publicId->toString(), $converted->path, AudioRenditionFormat::Opus, 128_000, $converted->lengthMs);
        $conversion = $start($converted->publicId->toString());
        $requests->run(static fn () => $requests->get($url($converted, 'format=opus')));
        // They pass the firewall and begin to wait.
        Coroutine::sleep(1.0);
        $requests->run(static function () use ($requests, $copied, $conversion, $start, $finish): void {
            $requests->get('/api/auth/me');
            foreach ($copied as $file) {
                $copy = $start($file->publicId->toString());
                $finish($copy);
            }
            $finish($conversion);
        });
    });
});

$answers = [];
foreach ($requests->answers as $path => $answer) {
    parse_str((string) parse_url($path, PHP_URL_QUERY), $query);
    $answers[($query['mode'] ?? '') === 'original' ? 'warm-up' : $query['id'] ?? $path] = $answer;
}
echo json_encode($answers, JSON_THROW_ON_ERROR);
