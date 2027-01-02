<?php

declare(strict_types=1);

/*
 * Child process of SharedConnectionTest: two coroutines use one connection by mistake. The first writes two rows in a
 * transaction, and the second sends a query while the first of them is under way.
 *
 * Arguments: the table. Prints as JSON the classes of both failures, or null.
 */

use App\Shared\Infrastructure\Doctrine\DedicatedConnectionFactory;
use App\Tests\Fixtures\Swoole\YieldingQueries;
use Doctrine\DBAL\Connection;
use Swoole\Coroutine;

require dirname(__DIR__, 3) . '/vendor/autoload.php';

[, $table] = array_map(strval(...), $_SERVER['argv']);

Coroutine\run(static function () use ($table): void {
    YieldingQueries::startIfDemanded();
    $connection = DedicatedConnectionFactory::fromUrl((string) getenv('OUTBOX_TEST_DATABASE_URL'));
    $connection->fetchOne('SELECT 1');
    $report = ['writer' => null, 'intruder' => null];
    $attempt = static function (string $name, Closure $work) use (&$report): void {
        try {
            $work();
        } catch (Throwable $failure) {
            $report[$name] = $failure::class;
        }
    };
    $writer = Coroutine::create(static fn () => $attempt('writer', static fn () => $connection->transactional(static function (Connection $connection) use ($table): void {
        $connection->executeStatement("INSERT INTO {$table} SELECT 1 FROM pg_sleep(0.3)");
        $connection->executeStatement("INSERT INTO {$table} VALUES (2)");
    })));
    $intruder = Coroutine::create(static function () use ($attempt, $connection): void {
        Coroutine::sleep(0.1);
        $attempt('intruder', static fn () => $connection->fetchOne('SELECT 1'));
    });
    Coroutine::join([$writer, $intruder], 30);
    echo json_encode($report, JSON_THROW_ON_ERROR);
});
