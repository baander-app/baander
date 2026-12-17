<?php

declare(strict_types=1);

/*
 * Child process of LoveSetRaceTest: a second PostgreSQL session that sets a member's love of a
 * song through the love store, in a transaction of its own, so its insert can wait on what the
 * test process holds and has not committed.
 *
 * Arguments: schema, application name, member ID and song ID. Prints {"set": true}, {"memberGone":
 * true} when the store reports the member's account gone, or the SQLSTATE of a failed statement as
 * {"sqlstate": "..."}.
 */

use App\Activity\Application\Exception\LoveMemberGoneException;
use App\Activity\Application\Port\LoveKind;
use App\Activity\Infrastructure\Doctrine\LoveStore;
use App\Shared\Domain\Model\Uuid;
use App\Tests\Fixtures\Catalog\ArtistImportIdentityRace;
use Doctrine\DBAL\Exception\DriverException;
use Symfony\Component\Clock\NativeClock;

require dirname(__DIR__, 3) . '/vendor/autoload.php';

$arguments = $_SERVER['argv'] ?? [];
if (count($arguments) !== 5) {
    throw new InvalidArgumentException('Expected four arguments.');
}
[, $schema, $application, $member, $song] = array_map(strval(...), $arguments);

$connection = ArtistImportIdentityRace::connect($schema, $application);
// Bounds a wait the test does not release; the test fails on the resulting error.
$connection->executeStatement("SET lock_timeout = '10s'");
$loves = new LoveStore(ArtistImportIdentityRace::entityManager($connection), new NativeClock());

$connection->beginTransaction();
try {
    $loves->set(Uuid::fromString($member), LoveKind::Song, Uuid::fromString($song));
    $connection->commit();
    echo json_encode(['set' => true], JSON_THROW_ON_ERROR);
} catch (LoveMemberGoneException) {
    $connection->rollBack();
    echo json_encode(['memberGone' => true], JSON_THROW_ON_ERROR);
} catch (DriverException $exception) {
    $connection->rollBack();
    echo json_encode(['sqlstate' => $exception->getSQLState()], JSON_THROW_ON_ERROR);
}
