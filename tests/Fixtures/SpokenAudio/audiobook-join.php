<?php

declare(strict_types=1);

/*
 * Child process of AccountDeletionSpokenAudioLockTest: joins two books with the production services over
 * its own PostgreSQL session, so it can wait on a lock that another session holds.
 *
 * Arguments: schema, application name, the ID of the book that stays and that of the joined one.
 * Prints {"done": true}, or {"failed": the database error}.
 */

use App\Shared\Domain\Model\Uuid;
use App\Tests\Fixtures\Catalog\ArtistImportIdentityRace;
use App\Tests\Fixtures\Party\PartyCreationRace;
use App\Tests\Fixtures\SpokenAudio\AudiobookFilingRace;
use Doctrine\DBAL\Exception\DriverException;

require dirname(__DIR__, 3) . '/vendor/autoload.php';

[, $schema, $application, $book, $joined] = array_map(strval(...), $_SERVER['argv'] ?? []);

$connection = PartyCreationRace::connect($schema, $application);
// Bounds a wait the test does not release; the test fails on the resulting error.
$connection->executeStatement("SET lock_timeout = '10s'");

try {
    AudiobookFilingRace::join(ArtistImportIdentityRace::entityManager($connection), Uuid::fromString($book), Uuid::fromString($joined));
    $outcome = ['done' => true];
} catch (DriverException $failure) {
    $outcome = ['failed' => $failure->getSQLState() . ' ' . $failure->getMessage()];
}

echo json_encode($outcome, JSON_THROW_ON_ERROR);
