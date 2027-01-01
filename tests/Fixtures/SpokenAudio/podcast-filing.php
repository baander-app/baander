<?php

declare(strict_types=1);

/*
 * Child process of AccountDeletionPodcastLockTest, AccountDeletionSubscriptionLockTest and PodcastImportRaceTest: files podcasts with the
 * production services over its own PostgreSQL session, so it can wait on a lock that another session holds.
 *
 * Arguments: schema, application name, and one of
 * - `file`, the ID of the library, and the path of a new episode below its folder;
 * - `move`, the ID of the library, and the old and the new path of an episode below its folder;
 * - `remove`, and the IDs of the shows to remove;
 * - `end`, the ID of the library, and the ID of the show whose subscription ends.
 * Prints {"done": true}, or {"failed": the database error}.
 */

use App\Shared\Domain\Model\Uuid;
use App\SpokenAudio\Infrastructure\Doctrine\PodcastFeedStore;
use App\SpokenAudio\Infrastructure\Doctrine\Repository\PodcastRepository;
use App\Tests\Fixtures\Catalog\ArtistImportIdentityRace;
use App\Tests\Fixtures\Party\PartyCreationRace;
use App\Tests\Fixtures\SpokenAudio\PodcastFilingRace;
use Doctrine\DBAL\Exception\DriverException;

require dirname(__DIR__, 3) . '/vendor/autoload.php';

$arguments = array_map(strval(...), $_SERVER['argv'] ?? []);
[, $schema, $application, $operation] = $arguments;

$connection = PartyCreationRace::connect($schema, $application);
// Bounds a wait the test does not release; the test fails on the resulting error.
$connection->executeStatement("SET lock_timeout = '10s'");
$manager = ArtistImportIdentityRace::entityManager($connection);

try {
    match ($operation) {
        'file' => PodcastFilingRace::file($manager, Uuid::fromString($arguments[4]), $arguments[5]),
        'move' => PodcastFilingRace::move($manager, Uuid::fromString($arguments[4]), $arguments[5], $arguments[6]),
        'remove' => PartyCreationRace::transaction($manager, null)->run(static fn () => new PodcastRepository($manager)->removeShows(array_slice($arguments, 4))),
        'end' => PartyCreationRace::transaction($manager, null)->run(static function () use ($manager, $connection, $arguments): void {
            new PodcastRepository($manager)->lockLibrary(Uuid::fromString($arguments[4]));
            new PodcastFeedStore($connection)->remove(Uuid::fromString($arguments[5]));
        }),
        default => throw new InvalidArgumentException("No operation {$operation}."),
    };
    $outcome = ['done' => true];
} catch (DriverException $failure) {
    $outcome = ['failed' => $failure->getSQLState() . ' ' . $failure->getMessage()];
}

echo json_encode($outcome, JSON_THROW_ON_ERROR);
