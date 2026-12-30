<?php

declare(strict_types=1);

/*
 * Child process of AccountDeletionConversionLockTest: queues a conversion for a member over its own
 * PostgreSQL session, so it can wait on a lock that another session holds.
 *
 * Arguments: schema, application name, the member's ID and the track key of the conversion.
 * Prints {"done": whether the member had a place for it}, or {"failed": the database error}.
 */

use App\Shared\Domain\Model\Uuid;
use App\Tests\Fixtures\Party\PartyCreationRace;
use App\Tests\Integration\AccountDeletionConversionLockTest;
use App\Transcode\Infrastructure\Doctrine\AudioRenditionRuntime;
use Doctrine\DBAL\Exception\DriverException;

require dirname(__DIR__, 3) . '/vendor/autoload.php';

[, $schema, $application, $member, $track] = array_map(strval(...), $_SERVER['argv'] ?? []);

$connection = PartyCreationRace::connect($schema, $application);
// Bounds a wait the test does not release; the test fails on the resulting error.
$connection->executeStatement("SET lock_timeout = '10s'");

try {
    $outcome = ['done' => new AudioRenditionRuntime($connection)->enqueue(AccountDeletionConversionLockTest::conversion($track), Uuid::fromString($member))];
} catch (DriverException $failure) {
    $outcome = ['failed' => $failure->getSQLState() . ' ' . $failure->getMessage()];
}

echo json_encode($outcome, JSON_THROW_ON_ERROR);
