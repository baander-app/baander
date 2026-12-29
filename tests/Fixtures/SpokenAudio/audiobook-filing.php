<?php

declare(strict_types=1);

/*
 * Child process of AudiobookImportRaceTest: files one disc of a book over its own PostgreSQL session,
 * so it can wait on a lock that another session holds.
 *
 * Arguments: schema, application name, the ID of the library and the number of the disc.
 * Prints {"done": true}, or {"failed": the database error}.
 */

use App\Shared\Domain\Model\Uuid;
use App\Tests\Fixtures\Catalog\ArtistImportIdentityRace;
use App\Tests\Fixtures\Party\PartyCreationRace;
use App\Tests\Fixtures\SpokenAudio\AudiobookFilingRace;
use Doctrine\DBAL\Exception\DriverException;

require dirname(__DIR__, 3) . '/vendor/autoload.php';

[, $schema, $application, $library, $disc] = array_map(strval(...), $_SERVER['argv'] ?? []);

$connection = PartyCreationRace::connect($schema, $application);
// Bounds a wait the test does not release; the test fails on the resulting error.
$connection->executeStatement("SET lock_timeout = '10s'");

try {
    AudiobookFilingRace::file(ArtistImportIdentityRace::entityManager($connection), Uuid::fromString($library), (int) $disc);
    $outcome = ['done' => true];
} catch (DriverException $failure) {
    $outcome = ['failed' => $failure->getSQLState() . ' ' . $failure->getMessage()];
}

echo json_encode($outcome, JSON_THROW_ON_ERROR);
