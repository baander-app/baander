<?php

declare(strict_types=1);

/*
 * Child process of LiveQueriesBesideRequestsTest: the projector and the snapshot reader work in one process with
 * requests that compute between their own queries, for longer together than either of the two needs by itself.
 *
 * Arguments: the schema with the tables and the ID of the member. Prints as JSON how often each of the two ran and
 * the classes of its failures.
 */

use App\Auth\Infrastructure\LiveUpdates\DoctrineCurrentUserAuthorityReader;
use App\Library\Infrastructure\LiveUpdates\DoctrineLibraryAudienceReader;
use App\Playlist\Infrastructure\LiveUpdates\DoctrinePlaylistAudienceReader;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Infrastructure\Doctrine\DedicatedConnectionFactory;
use App\Shared\Infrastructure\LiveUpdates\DoctrineLiveChangeProjector;
use App\Shared\Infrastructure\LiveUpdates\DoctrineLiveRevisionStore;
use App\Shared\Infrastructure\LiveUpdates\DoctrineLiveSnapshotReader;
use App\Tests\Fixtures\Swoole\YieldingQueries;
use Doctrine\DBAL\Connection;
use Swoole\Atomic;
use Swoole\Coroutine;
use Swoole\Coroutine\WaitGroup;

require dirname(__DIR__, 3) . '/vendor/autoload.php';

const REQUESTS = 10;
const COMPUTING_NANOSECONDS = 40_000_000;
const ROUNDS = ['projections' => 10, 'snapshots' => 2];

[, $schema, $member] = array_map(strval(...), $_SERVER['argv']);
$open = static fn (): Connection => DedicatedConnectionFactory::fromUrl((string) getenv('OUTBOX_TEST_DATABASE_URL'));

Coroutine\run(static function () use ($open, $schema, $member): void {
    YieldingQueries::startIfDemanded();
    $report = array_map(static fn (int $rounds): array => ['rounds' => $rounds, 'failures' => []], ROUNDS);
    $done = new Atomic(0);
    for ($request = 0; $request < REQUESTS; ++$request) {
        Coroutine::create(static function () use ($open, $done): void {
            $connection = $open();
            while ($done->get() === 0) {
                $connection->fetchOne('SELECT 1');
                $until = hrtime(true) + COMPUTING_NANOSECONDS;
                while (hrtime(true) < $until) {
                }
            }
        });
    }
    $work = [
        'projections' => static fn (Connection $connection): int => new DoctrineLiveChangeProjector($connection)->project(),
        'snapshots' => static fn (Connection $connection): object => new DoctrineLiveSnapshotReader(
            $connection,
            new DoctrineCurrentUserAuthorityReader($connection),
            new DoctrineLibraryAudienceReader($connection),
            new DoctrinePlaylistAudienceReader($connection),
            new DoctrineLiveRevisionStore($connection),
        )->read(Uuid::fromString($member)),
    ];
    $group = new WaitGroup();
    foreach ($work as $name => $run) {
        $group->add();
        Coroutine::create(static function () use ($open, $schema, $name, $run, $group, &$report): void {
            $connection = $open();
            for ($round = 0; $round < ROUNDS[$name]; ++$round) {
                // A failure closes the connection, and the next session begins with the server's path.
                $connection->executeStatement('SET search_path TO ' . $schema . ', public');
                try {
                    $run($connection);
                } catch (Throwable $failure) {
                    $report[$name]['failures'][] = $failure::class;
                }
            }
            $group->done();
        });
    }
    $group->wait();
    $done->set(1);
    echo json_encode($report, JSON_THROW_ON_ERROR);
});
