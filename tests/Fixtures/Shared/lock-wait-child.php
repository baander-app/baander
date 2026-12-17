<?php

declare(strict_types=1);

/*
 * Child process of LockWaitObserverTest: runs SQL statements in one transaction over its own
 * PostgreSQL session, so the test can watch which lock it waits on.
 *
 * Arguments: schema, application name and a JSON list of statements. Prints {"done": true} once
 * the transaction has committed.
 */

use App\Tests\Fixtures\Catalog\ArtistImportIdentityRace;

require dirname(__DIR__, 3) . '/vendor/autoload.php';

$arguments = array_map(strval(...), $_SERVER['argv'] ?? []);
if (count($arguments) !== 4) {
    throw new InvalidArgumentException('Expected a schema, an application name and a JSON list of statements.');
}
[, $schema, $application, $statements] = $arguments;

$connection = ArtistImportIdentityRace::connect($schema, $application);
// Bounds a wait the test does not release; the test fails on the resulting error.
$connection->executeStatement("SET lock_timeout = '10s'");
$connection->beginTransaction();
foreach (json_decode($statements, true, flags: JSON_THROW_ON_ERROR) as $statement) {
    $connection->executeQuery((string) $statement)->free();
}
$connection->commit();

echo json_encode(['done' => true], JSON_THROW_ON_ERROR);
