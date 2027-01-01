<?php

declare(strict_types=1);

/*
 * Child process of KeptLibraryFolderRaceTest: deletes the folders of kept libraries that do not exist,
 * over its own PostgreSQL session, so it can wait on the lock that the creation of a library holds.
 *
 * Arguments: schema, application name, storage directory. Prints {"done": true}.
 */

use App\Tests\Fixtures\Library\KeptLibraryFolderRace;
use App\Tests\Fixtures\Library\LibraryScanClaimRace;

require dirname(__DIR__, 3) . '/vendor/autoload.php';

[, $schema, $application, $storage] = array_map(strval(...), $_SERVER['argv'] ?? []);

$connection = LibraryScanClaimRace::connect($schema, $application);
// Bounds a wait the test does not release; the test fails on what the clean-up then left.
$connection->executeStatement("SET lock_timeout = '10s'");
$manager = LibraryScanClaimRace::entityManager($connection);
KeptLibraryFolderRace::abandonedFolders($manager, LibraryScanClaimRace::repository($manager), $storage)->delete();

echo json_encode(['done' => true], JSON_THROW_ON_ERROR);
