<?php

declare(strict_types=1);

/*
 * Child process of AccountDeletionSpokenAudioLockTest: imports a file of an audiobook under its new name
 * with the production services over its own PostgreSQL session, so it can wait on a lock that another
 * session holds.
 *
 * Arguments: schema, application name, the ID of the library, and the old and the new path below its folder.
 * Prints {"done": true}, or {"failed": the database error}.
 */

use App\Shared\Domain\Model\Uuid;
use App\Tests\Fixtures\Catalog\ArtistImportIdentityRace;
use App\Tests\Fixtures\Party\PartyCreationRace;
use App\Tests\Fixtures\SpokenAudio\AudiobookFilingRace;
use Doctrine\DBAL\Exception\DriverException;

require dirname(__DIR__, 3) . '/vendor/autoload.php';

[, $schema, $application, $library, $from, $to] = array_map(strval(...), $_SERVER['argv'] ?? []);

$connection = PartyCreationRace::connect($schema, $application);
// Bounds a wait the test does not release; the test fails on the resulting error.
$connection->executeStatement("SET lock_timeout = '10s'");

try {
    AudiobookFilingRace::move(ArtistImportIdentityRace::entityManager($connection), Uuid::fromString($library), $from, $to);
    $outcome = ['done' => true];
} catch (DriverException $failure) {
    $outcome = ['failed' => $failure->getSQLState() . ' ' . $failure->getMessage()];
}

echo json_encode($outcome, JSON_THROW_ON_ERROR);
