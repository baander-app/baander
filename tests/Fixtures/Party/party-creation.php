<?php

declare(strict_types=1);

/*
 * Child process of PartyCreationLimitRaceTest: creates a party over its own PostgreSQL session,
 * so it can wait on the creations lock the test process holds while it creates another party.
 *
 * Arguments: schema, application name, the host's user ID and the number of parties the server
 * allows at once. Prints {"created": public ID} for the party it created, or {"refused": reason}
 * when the creation was refused.
 */

use App\Party\Application\Exception\PartyRefusedException;
use App\Shared\Domain\Model\Uuid;
use App\Tests\Fixtures\Party\PartyCreationRace;

require dirname(__DIR__, 3) . '/vendor/autoload.php';

$arguments = $_SERVER['argv'] ?? [];
if (count($arguments) !== 5) {
    throw new InvalidArgumentException('Expected four arguments.');
}
[, $schema, $application, $host, $concurrentLimit] = array_map(strval(...), $arguments);

$connection = PartyCreationRace::connect($schema, $application);
// Bounds a wait the test does not release; the test fails on the resulting error.
$connection->executeStatement("SET lock_timeout = '10s'");
$manager = PartyCreationRace::entityManager($connection);

try {
    $session = PartyCreationRace::create($manager, Uuid::fromString($host), (int) $concurrentLimit);
    echo json_encode(['created' => $session->getPublicId()->toString()], JSON_THROW_ON_ERROR);
} catch (PartyRefusedException $exception) {
    echo json_encode(['refused' => $exception->details['reason']], JSON_THROW_ON_ERROR);
}
