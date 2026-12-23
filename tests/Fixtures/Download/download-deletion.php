<?php

declare(strict_types=1);

/*
 * Child process of DownloadAccountDeletionLockTest and DownloadRequestLockTest: runs one command
 * over its own PostgreSQL session, so it can wait on a lock the test process holds.
 *
 * Arguments: schema, application name, the command and its arguments:
 *   delete <email>                                  deletes the account
 *   progress <download ID> <generation> <holder>    the lease holder records progress
 *   renew <download ID> <generation> <holder>       the lease holder renews its lease
 *   request <user ID> <device ID> <size>            the member requests a download, of the source file for size 0
 * Prints the outcome as JSON: {"done": true} for a deletion, {"done": whether the write took} for
 * a lease holder's write, {"done": whether the member's limit admitted it} for a request, or
 * {"failed": the database error}.
 */

use App\Download\Domain\Model\DownloadLease;
use App\Download\Domain\Model\PreparationStage;
use App\Download\Infrastructure\Doctrine\OfflineDownloadRepository;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Tests\Fixtures\Download\DownloadDeletionRace;
use App\Tests\Fixtures\Party\PartyCreationRace;
use App\Tests\Integration\DownloadRequestLockTest;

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
$manager = DownloadDeletionRace::entityManager($connection);
$lease = static fn (): DownloadLease => new DownloadLease(Uuid::fromString($parameters[0]), (int) $parameters[1], $parameters[2]);

$outcome = DownloadDeletionRace::outcome(match ($command) {
    'delete' => static fn () => DownloadDeletionRace::delete($manager, $parameters[0]),
    'progress' => static fn (): bool => new OfflineDownloadRepository($manager)->recordProgress($lease(), PreparationStage::Video, 40),
    'request' => static fn (): bool => DownloadRequestLockTest::request($manager, Uuid::fromString($parameters[0]), PublicId::fromString($parameters[1]), (int) $parameters[2]),
    'renew' => static fn (): bool => new OfflineDownloadRepository($manager)->renew($lease(), 60),
    default => throw new InvalidArgumentException('Unknown command ' . $command . '.'),
});

echo json_encode($outcome, JSON_THROW_ON_ERROR);
