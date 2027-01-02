<?php

declare(strict_types=1);

/*
 * Child process of CancelledQueryTest: a coroutine is cancelled while its query waits for a lock that another session
 * holds. Prints as JSON the class of its failure and what the next query on the same connection returns.
 */

use App\Shared\Infrastructure\Doctrine\DedicatedConnectionFactory;
use App\Tests\Fixtures\Swoole\YieldingQueries;
use Doctrine\DBAL\Connection;
use Swoole\Coroutine;

require dirname(__DIR__, 3) . '/vendor/autoload.php';

Coroutine\run(static function (): void {
    YieldingQueries::startIfDemanded();
    $open = static fn (): Connection => DedicatedConnectionFactory::fromUrl((string) getenv('OUTBOX_TEST_DATABASE_URL'));
    $lock = "SELECT pg_advisory_xact_lock(hashtextextended('cancelled-query', " . getmypid() . '))';
    $holder = $open();
    $holder->beginTransaction();
    $holder->executeQuery($lock)->free();

    $connection = $open();
    $backend = $connection->fetchOne('SELECT pg_backend_pid()');
    $report = [];
    $waiting = Coroutine::create(static function () use ($connection, $lock, &$report): void {
        try {
            $connection->transactional(static fn () => $connection->executeQuery($lock)->free());
        } catch (Throwable $failure) {
            $report['failure'] = $failure::class;
        }
        $report['next'] = $connection->fetchOne('SELECT 1');
    });
    while ($holder->fetchOne('SELECT cardinality(pg_blocking_pids(?))', [$backend]) === 0) {
        Coroutine::sleep(0.01);
    }
    Coroutine::cancel($waiting);
    Coroutine::join([$waiting], 10);
    $holder->rollBack();
    echo json_encode($report, JSON_THROW_ON_ERROR);
});
