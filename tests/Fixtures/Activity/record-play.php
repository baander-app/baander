<?php

declare(strict_types=1);

/**
 * Child process of the play races: a second PostgreSQL session that records a member's play of a
 * song through the production handler, so its row lock and its insert can wait on what another
 * session holds and has not committed.
 *
 * Arguments: schema, application name and the play as JSON.
 */

use App\Activity\Application\Exception\MemberGoneException;
use App\Shared\Application\Exception\NotFoundException;
use App\Shared\Application\Exception\TransactionDeadlockException;
use App\Tests\Fixtures\Activity\PlayRace;
use App\Tests\Fixtures\Catalog\ArtistImportIdentityRace;
use Doctrine\DBAL\Exception\DriverException;

require dirname(__DIR__, 3) . '/vendor/autoload.php';

$arguments = $_SERVER['argv'] ?? [];
if (count($arguments) !== 4) {
    throw new InvalidArgumentException('Expected three arguments.');
}
[, $schema, $application, $play] = array_map(strval(...), $arguments);

$connection = ArtistImportIdentityRace::connect($schema, $application);
// Bounds a wait the test does not release; the test fails on the resulting error.
$connection->executeStatement("SET lock_timeout = '10s'");

try {
    $plays = PlayRace::record(ArtistImportIdentityRace::entityManager($connection), json_decode($play, true, flags: JSON_THROW_ON_ERROR));
    echo json_encode(['plays' => $plays], JSON_THROW_ON_ERROR);
} catch (NotFoundException) {
    echo json_encode(['notFound' => true], JSON_THROW_ON_ERROR);
} catch (MemberGoneException) {
    echo json_encode(['memberGone' => true], JSON_THROW_ON_ERROR);
} catch (TransactionDeadlockException $deadlock) {
    $previous = $deadlock->getPrevious();
    echo json_encode(['sqlstate' => $previous instanceof DriverException ? $previous->getSQLState() : null], JSON_THROW_ON_ERROR);
} catch (DriverException $exception) {
    echo json_encode(['sqlstate' => $exception->getSQLState()], JSON_THROW_ON_ERROR);
}
