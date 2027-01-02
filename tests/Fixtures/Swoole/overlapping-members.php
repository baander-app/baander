<?php

declare(strict_types=1);

/*
 * Child process of OverlappingMembersTest: several members use the API at once in one process, each from several
 * coroutines, and their queries let the others run while they wait.
 *
 * Arguments: the directory of the kernel with the members and the jobs (members.json, jobs.json), and `shared` when
 * the kernel shares its token storage on purpose. Prints as JSON what a member got that is not theirs or was refused,
 * how many of the jobs, all started by hand at once, were recorded, and the most connections open for that at once.
 */

use App\Scheduler\Infrastructure\Doctrine\PerCallManualOccurrenceRecorder;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Infrastructure\Doctrine\DedicatedConnectionFactory;
use App\Tests\Fixtures\Swoole\OverlappingRequestsKernel;
use App\Tests\Fixtures\Swoole\YieldingQueries;
use App\Tests\Fixtures\Transcode\CoroutineRequests;
use Doctrine\DBAL\Connection;
use Swoole\Coroutine;
use Swoole\Coroutine\WaitGroup;
use Symfony\Component\Dotenv\Dotenv;

require dirname(__DIR__, 3) . '/vendor/autoload.php';

$_SERVER['APP_ENV'] = $_ENV['APP_ENV'] = 'test';
new Dotenv()->bootEnv(dirname(__DIR__, 3) . '/.env');

const COROUTINES_PER_MEMBER = 3;

[, $directory, $variant] = array_map(strval(...), $_SERVER['argv']);
$kernel = new OverlappingRequestsKernel($directory, (string) getenv('OUTBOX_TEST_DATABASE_URL'), $variant === 'shared');
$kernel->boot();
$container = $kernel->getContainer();
$opened = [];
$peak = 0;
$recorder = new PerCallManualOccurrenceRecorder(static function () use (&$opened, &$peak): Connection {
    $opened[] = $connection = DedicatedConnectionFactory::fromUrl((string) getenv('OUTBOX_TEST_DATABASE_URL'));
    $inUse = array_filter($opened, static fn (Connection $one): bool => $one === $connection || $one->isConnected());
    $peak = max($peak, count($inUse));

    return $connection;
});
$read = static fn (string $name): array => json_decode((string) file_get_contents($directory . '/' . $name . '.json'), true, flags: JSON_THROW_ON_ERROR);

Coroutine\run(static function () use ($container, $recorder, $read, &$peak): void {
    YieldingQueries::startIfDemanded();
    $wrong = [];
    $group = new WaitGroup();
    foreach ($read('members') as ['id' => $id, 'key' => $key, 'token' => $token]) {
        $requests = new CoroutineRequests($container, $key, $token);
        $owner = static fn (array $body): string => $body['data']['ownerPublicId'] ?? $body['ownerPublicId'] ?? 'nobody';
        /** Every answer succeeds and names the member as its owner. */
        $expect = static function (string $method, string $path, ?array $body, Closure $ownerOf) use ($requests, $id, &$wrong): array {
            $answer = $requests->send($method, $path, $body);
            $found = $answer['status'] < 300 ? $ownerOf($answer['body']) : 'status ' . $answer['status'];
            if ($found !== $id) {
                $wrong[] = sprintf('%s %s of %s: %s', $method, strtok($path, '?'), $id, $found);
            }

            return $answer['body'];
        };
        for ($i = 0; $i < COROUTINES_PER_MEMBER; ++$i) {
            $group->add();
            $requests->run(static function () use ($expect, $group, $id, $owner): void {
                Coroutine::defer(static fn () => $group->done());
                $expect('GET', '/api/auth/me', null, static fn (array $body): string => $body['data']['publicId']);
                $playlist = $expect('POST', '/api/playlists/', ['name' => 'Af ' . $id, 'description' => null, 'isPublic' => false], $owner);
                $path = '/api/playlists/' . ($playlist['publicId'] ?? str_repeat('x', 21));
                $expect('PATCH', $path, ['name' => 'Ny fra ' . $id], $owner);
                $expect('GET', $path, null, $owner);
                $expect('GET', '/api/playlists/', null, static fn (array $body): string => implode(', ', array_column($body['data'], 'ownerPublicId') |> array_unique(...)));
            });
        }
    }
    $group->wait();

    $recorded = 0;
    foreach ($read('jobs') as $job) {
        $group->add();
        Coroutine::create(static function () use ($recorder, $job, $group, &$recorded): void {
            try {
                $recorded += $recorder->record(Uuid::fromString($job), Uuid::v7()) === null ? 0 : 1;
            } catch (Throwable $error) {
                fwrite(STDERR, $error->getMessage() . "\n");
            } finally {
                $group->done();
            }
        });
    }
    $group->wait();
    echo json_encode(['wrong' => $wrong, 'recorded' => $recorded, 'connections' => $peak], JSON_THROW_ON_ERROR);
});
