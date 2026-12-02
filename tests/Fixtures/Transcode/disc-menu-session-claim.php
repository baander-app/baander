<?php

declare(strict_types=1);

/*
 * Child process of DiscMenuSessionClaimRaceTest: claims one disc menu session with its own
 * worker token over its own PostgreSQL session, so it can wait on the row lock the test holds.
 *
 * Arguments: schema, application name, session ID and worker token. Prints whether the claim
 * succeeded and the token it holds as JSON.
 */

use App\Shared\Domain\Model\Uuid;
use App\Tests\Fixtures\Library\LibraryScanClaimRace;
use App\Tests\Fixtures\Transcode\DiscMenuSessionRace;

require dirname(__DIR__, 3) . '/vendor/autoload.php';

$arguments = $_SERVER['argv'] ?? [];
if (count($arguments) !== 5) {
    throw new InvalidArgumentException('Expected four arguments.');
}
[, $schema, $application, $sessionId, $token] = array_map(strval(...), $arguments);

$connection = LibraryScanClaimRace::connect($schema, $application);
// Bounds a wait the test does not release; the test fails on the resulting error.
$connection->executeStatement("SET lock_timeout = '10s'");

$claim = DiscMenuSessionRace::store($connection)->claim(Uuid::fromString($sessionId), $token, 30);

echo json_encode(['claimed' => $claim !== null, 'token' => $claim?->token], JSON_THROW_ON_ERROR);
