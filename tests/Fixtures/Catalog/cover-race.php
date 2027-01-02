<?php

declare(strict_types=1);

/*
 * Child process of CoverRaceTest: a second PostgreSQL session that can wait on the album or artist that the test holds.
 *
 * Arguments: schema, application name, operation (set, remove or extract), and the kind of the owner (album or artist)
 * with its public ID, or for extract the album's ID alone. Prints what CoverRace answers.
 */

use App\Catalog\Application\Command\Cover\CoverOwner;
use App\Shared\Domain\Model\Uuid;
use App\Tests\Fixtures\Catalog\ArtistImportIdentityRace;
use App\Tests\Fixtures\Catalog\CoverRace;

require dirname(__DIR__, 3) . '/vendor/autoload.php';

[, $schema, $application, $operation, $owner] = $arguments = array_map(strval(...), $_SERVER['argv'] ?? []);
$connection = ArtistImportIdentityRace::connect($schema, $application);
// Bounds a wait the test does not release; the test fails on the resulting error.
$connection->executeStatement("SET lock_timeout = '10s'");
$manager = ArtistImportIdentityRace::entityManager($connection);

echo json_encode(match ($operation) {
    'set' => CoverRace::set($manager, CoverOwner::from($owner), $arguments[5]),
    'remove' => CoverRace::remove($manager, CoverOwner::from($owner), $arguments[5]),
    'extract' => CoverRace::extract($manager, new Uuid($owner)),
    default => throw new InvalidArgumentException("No operation {$operation}."),
}, JSON_THROW_ON_ERROR);
