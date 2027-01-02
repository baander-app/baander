<?php

declare(strict_types=1);

/*
 * Child process of ArtistMergeRaceTest: a second PostgreSQL session that can wait on the artist
 * rows the test process holds locked, or on rows it has written and not committed.
 *
 * Arguments: schema, application name, mode, artist ID and a second ID. In mode "credit" it
 * credits the artist on the song the second ID names as featured in one transaction and prints
 * {"credited": true}, or the SQLSTATE of the failure as {"sqlstate": "..."}. In mode "uncredited" it
 * locks the artist through the merge port's lockUncredited() in one transaction and prints the IDs it returned.
 * In mode "merge" it locks the artist and the target artist the second ID names and merges the
 * artist into the target through the merge port in one transaction, as a match apply does, and
 * prints {"merged": true, "imagesToDiscard": [...]}, or the SQLSTATE of the failure as
 * {"sqlstate": "..."}. In mode "recommend" it stores a member's recommendation from the artist to the
 * artist the second ID names, as the API does, and prints {"stored": true}, or {"notFound": true}.
 */

use App\Recommendation\Application\Command\CreateRecommendationCommand;
use App\Recommendation\Application\CommandHandler\CreateRecommendationHandler;
use App\Recommendation\Infrastructure\Doctrine\Repository\RecommendationRepository;
use App\Shared\Application\Exception\NotFoundException;
use App\Shared\Domain\Model\Uuid;
use App\Tests\Fixtures\Party\PartyCreationRace;
use App\Tests\Fixtures\Catalog\ArtistImportIdentityRace;
use App\Tests\Fixtures\Catalog\ArtistMergeRace;
use Doctrine\DBAL\Exception\DriverException;

require dirname(__DIR__, 3) . '/vendor/autoload.php';

$arguments = $_SERVER['argv'] ?? [];
if (count($arguments) !== 6) {
    throw new InvalidArgumentException('Expected five arguments.');
}
[, $schema, $application, $mode, $artistId, $otherId] = array_map(strval(...), $arguments);

$connection = ArtistImportIdentityRace::connect($schema, $application);
// Bounds a wait the test does not release; the test fails on the resulting error.
$connection->executeStatement("SET lock_timeout = '10s'");

if ($mode === 'recommend') {
    $manager = ArtistImportIdentityRace::entityManager($connection);
    try {
        new CreateRecommendationHandler(new RecommendationRepository($manager), PartyCreationRace::transaction($manager, null))(
            new CreateRecommendationCommand('artist', $artistId, 'artist', $otherId, 0.5, new Uuid(), 'default', null),
        );
        echo json_encode(['stored' => true], JSON_THROW_ON_ERROR);
    } catch (NotFoundException) {
        echo json_encode(['notFound' => true], JSON_THROW_ON_ERROR);
    }

    return;
}

$connection->beginTransaction();
if ($mode === 'uncredited') {
    $merges = ArtistImportIdentityRace::entityManager($connection) |> ArtistMergeRace::merges(...);
    $locked = $merges->lockUncredited([Uuid::fromString($artistId)]);
    $connection->commit();
    echo json_encode(array_map(static fn (Uuid $id): string => $id->toString(), $locked), JSON_THROW_ON_ERROR);

    return;
}

try {
    if ($mode === 'merge') {
        $merges = ArtistImportIdentityRace::entityManager($connection) |> ArtistMergeRace::merges(...);
        $merges->lockInIdOrder([Uuid::fromString($artistId), Uuid::fromString($otherId)]);
        $removal = $merges->merge(Uuid::fromString($artistId), Uuid::fromString($otherId));
        $connection->commit();
        echo json_encode(
            ['merged' => true, 'imagesToDiscard' => array_map(static fn (Uuid $image): string => $image->toString(), $removal->imagesToDiscard)],
            JSON_THROW_ON_ERROR,
        );

        return;
    }

    $connection->executeStatement(
        "INSERT INTO artist_song (id, artist_id, song_id, role, credited_name) VALUES (:id, :artistId, :songId, 'featured', 'Guest')",
        ['id' => (new Uuid())->toString(), 'artistId' => $artistId, 'songId' => $otherId],
    );
    $connection->commit();
    echo json_encode(['credited' => true], JSON_THROW_ON_ERROR);
} catch (DriverException $exception) {
    $connection->rollBack();
    echo json_encode(['sqlstate' => $exception->getSQLState()], JSON_THROW_ON_ERROR);
}
