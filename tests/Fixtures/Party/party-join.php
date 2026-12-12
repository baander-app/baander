<?php

declare(strict_types=1);

/*
 * Child process of PartyJoinRaceTest: runs one party command over its own PostgreSQL session, so
 * it can wait on a lock the test process holds.
 *
 * Arguments: schema, application name, the command and its arguments:
 *   join <user ID> <party ID>
 *   invite <host's user ID> <party ID> <invitee's public ID>
 *   end <host's user ID> <party ID>
 *   disable <user ID>, which locks the user's row FOR NO KEY UPDATE as account departure does,
 *     counts the user's live participations and disables the account.
 * Prints the outcome as JSON: {"done": true}, {"refused": code}, {"not_found": message},
 * {"denied": message}, or for disable {"live": count}.
 */

use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Tests\Fixtures\Party\PartyCreationRace;
use App\Tests\Fixtures\Party\PartyJoinRace;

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
$manager = PartyCreationRace::entityManager($connection);

$outcome = match ($command) {
    'join' => PartyJoinRace::outcome(static fn () => PartyJoinRace::join($manager, Uuid::fromString($parameters[0]), Uuid::fromString($parameters[1]))),
    'invite' => PartyJoinRace::outcome(static fn () => PartyJoinRace::invite($manager, Uuid::fromString($parameters[0]), Uuid::fromString($parameters[1]), PublicId::fromString($parameters[2]))),
    'end' => PartyJoinRace::outcome(static fn () => PartyJoinRace::end($manager, Uuid::fromString($parameters[0]), Uuid::fromString($parameters[1]))),
    'disable' => $connection->transactional(static function () use ($connection, $parameters): array {
        $connection->fetchOne('SELECT 1 FROM users WHERE id = ? FOR NO KEY UPDATE', [$parameters[0]]);
        $live = (int) $connection->fetchOne('SELECT count(*) FROM party_participants WHERE user_id = ? AND left_at IS NULL', [$parameters[0]]);
        $connection->executeStatement('UPDATE users SET disabled = true WHERE id = ?', [$parameters[0]]);

        return ['live' => $live];
    }),
    default => throw new InvalidArgumentException('Unknown command ' . $command . '.'),
};

echo json_encode($outcome, JSON_THROW_ON_ERROR);
