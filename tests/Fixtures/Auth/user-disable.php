<?php

declare(strict_types=1);

/*
 * Child process of UserDisableRaceTest: disables a user over its own PostgreSQL session, so it
 * reads the user before the row lock the test process holds and then waits on that lock.
 *
 * Arguments: schema, application name, the user's email address, and "guest-expiry" to disable
 * as the guest expiry does or "administrator" to disable as an administrator does. Prints
 * {"name": string, "disabled": bool} for the user the disable answers with.
 */

use App\Tests\Fixtures\Auth\OAuthRevocationRace;
use App\Tests\Fixtures\Auth\SuperAdminRemovalRace;

require dirname(__DIR__, 3) . '/vendor/autoload.php';

$arguments = $_SERVER['argv'] ?? [];
if (count($arguments) !== 5) {
    throw new InvalidArgumentException('Expected four arguments.');
}
[, $schema, $application, $email, $disable] = array_map(strval(...), $arguments);

$connection = OAuthRevocationRace::connect($schema, $application);
// Bounds a wait the test does not release; the test fails on the resulting error.
$connection->executeStatement("SET lock_timeout = '10s'");
$manager = OAuthRevocationRace::entityManager($connection);

$user = SuperAdminRemovalRace::disable($manager, $email, match ($disable) {
    'guest-expiry' => new DateTimeImmutable(),
    'administrator' => null,
    default => throw new InvalidArgumentException('Unknown disable: ' . $disable),
});
echo json_encode(['name' => $user->getName(), 'disabled' => $user->isDisabled()], JSON_THROW_ON_ERROR);
