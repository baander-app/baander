<?php

declare(strict_types=1);

/*
 * Child process of PartyDeletionLockOrderTest: runs one command over its own PostgreSQL session,
 * so it can wait on a lock the test process or another child holds.
 *
 * Arguments: schema, application name, the command and its arguments:
 *   delete <email>                                    deletes the account
 *   invite <host's user ID> <party ID> <public ID>    the host invites the user
 *   remove <party ID> <public ID>                     an administrator removes the user
 *   purge                                             purges the ended parties
 *   record <administrator's user ID>                  records that the administrator ended a party
 * Prints the outcome as JSON: {"done": true}, or for purge {"done": outcome}, {"refused": code},
 * {"not_found": message}, {"denied": message} or {"failed": the database error}.
 */

use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Tests\Fixtures\Party\PartyCreationRace;
use App\Tests\Fixtures\Party\PartyDeletionRace;

require dirname(__DIR__, 3) . '/vendor/autoload.php';

$arguments = array_map(strval(...), $_SERVER['argv'] ?? []);
if (count($arguments) < 4) {
    throw new InvalidArgumentException('Expected a schema, an application name and a command.');
}
[, $schema, $application, $command] = $arguments;
$parameters = array_slice($arguments, 4);

$connection = PartyCreationRace::connect($schema, $application);
// Bounds a wait the test does not release; the test fails on the resulting error.
$connection->executeStatement("SET lock_timeout = '10s'");
$manager = PartyDeletionRace::entityManager($connection);

$outcome = PartyDeletionRace::outcome(match ($command) {
    'delete' => static fn () => PartyDeletionRace::delete($manager, $parameters[0]),
    'invite' => static fn () => PartyDeletionRace::invite($manager, Uuid::fromString($parameters[0]), Uuid::fromString($parameters[1]), PublicId::fromString($parameters[2])),
    'remove' => static fn () => PartyDeletionRace::removeByAdministrator($manager, Uuid::fromString($parameters[0]), PublicId::fromString($parameters[1])),
    'purge' => static fn () => PartyDeletionRace::purge($manager),
    'record' => static fn () => PartyDeletionRace::recordEndedParty($connection, $parameters[0]),
    default => throw new InvalidArgumentException('Unknown command ' . $command . '.'),
});

echo json_encode($outcome, JSON_THROW_ON_ERROR);
