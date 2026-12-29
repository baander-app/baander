<?php

declare(strict_types=1);

/*
 * Child process of AccountDeletionReadingLockTest: joins two issues through the production handler
 * over its own PostgreSQL session, so it can wait on a lock that another session holds.
 *
 * Arguments: schema, application name, the public ID of the issue that stays and that of the joined one.
 * Prints {"done": true}, or {"failed": the database error}.
 */

use App\Library\Infrastructure\Filesystem\LibraryMediaFiles;
use App\Reading\Application\Command\JoinIssuesCommand;
use App\Reading\Application\CommandHandler\IssueCorrection;
use App\Reading\Application\CommandHandler\JoinIssuesHandler;
use App\Reading\Application\Service\IssueCoverStore;
use App\Reading\Application\Service\IssueFiling;
use App\Reading\Domain\Service\IssueNameParser;
use App\Reading\Domain\Service\PublicationTitleKey;
use App\Reading\Infrastructure\Doctrine\ReadingPositionStore;
use App\Reading\Infrastructure\Doctrine\Repository\PublicationRepository;
use App\Shared\Domain\Model\PublicId;
use App\Tests\Fixtures\Catalog\ArtistImportIdentityRace;
use App\Tests\Fixtures\Party\PartyCreationRace;
use Doctrine\DBAL\Exception\DriverException;

require dirname(__DIR__, 3) . '/vendor/autoload.php';

[, $schema, $application, $issue, $joined] = array_map(strval(...), $_SERVER['argv'] ?? []);

$connection = PartyCreationRace::connect($schema, $application);
// Bounds a wait the test does not release; the test fails on the resulting error.
$connection->executeStatement("SET lock_timeout = '10s'");
$manager = ArtistImportIdentityRace::entityManager($connection);
$publications = new PublicationRepository($manager);
$positions = new ReadingPositionStore($manager);
// A join stores no cover and looks for no file, so neither is asked.
$covers = new ReflectionClass(IssueCoverStore::class)->newInstanceWithoutConstructor();
$files = new ReflectionClass(LibraryMediaFiles::class)->newInstanceWithoutConstructor();
$join = new JoinIssuesHandler(
    new IssueCorrection($publications, PartyCreationRace::transaction($manager, null)),
    $publications,
    new IssueFiling($publications, $positions, $files, $covers, new IssueNameParser(), new PublicationTitleKey()),
);

try {
    $join(new JoinIssuesCommand(PublicId::fromString($issue), PublicId::fromString($joined)));
    $outcome = ['done' => true];
} catch (DriverException $failure) {
    $outcome = ['failed' => $failure->getSQLState() . ' ' . $failure->getMessage()];
}

echo json_encode($outcome, JSON_THROW_ON_ERROR);
