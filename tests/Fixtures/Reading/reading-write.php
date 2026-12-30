<?php

declare(strict_types=1);

/*
 * Child process of the reading race tests: runs one write of the production code over its own
 * PostgreSQL session, so it can wait on a lock that another session holds.
 *
 * Arguments: schema, application name, and
 *   join <public ID of the issue that stays> <that of the joined one>
 *   change-mark <member's ID> <public ID of the mark> <color>
 *   bookmark <member's ID> <public ID of the issue> <page>, without a note
 *   take-path <library's ID> <hash of a known file> <its former path> <the path it took from another file>
 * Prints {"done": true}, or {"failed": the database error}.
 */

use App\Library\Application\Message\DiscoveredFile;
use App\Library\Infrastructure\Doctrine\Repository\LibraryFileIndexRepository;
use App\Library\Infrastructure\Filesystem\LibraryMediaFiles;
use App\Reading\Application\Command\ChangeMarkCommand;
use App\Reading\Application\Command\JoinIssuesCommand;
use App\Reading\Application\Command\SetBookmarkCommand;
use App\Reading\Application\CommandHandler\ChangeMarkHandler;
use App\Reading\Application\CommandHandler\IssueCorrection;
use App\Reading\Application\CommandHandler\JoinIssuesHandler;
use App\Reading\Application\CommandHandler\SetBookmarkHandler;
use App\Reading\Application\DTO\PreparedIssueFile;
use App\Reading\Application\Service\IssueCoverStore;
use App\Reading\Application\Service\IssueFiling;
use App\Reading\Domain\Service\IssueNameParser;
use App\Reading\Domain\Service\PublicationTitleKey;
use App\Reading\Infrastructure\Doctrine\PageMarkStore;
use App\Reading\Infrastructure\Doctrine\ReadingPositionStore;
use App\Reading\Infrastructure\Doctrine\Repository\PublicationRepository;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use App\Tests\Fixtures\Catalog\ArtistImportIdentityRace;
use App\Tests\Fixtures\Party\PartyCreationRace;
use App\Tests\Fixtures\Reading\ReadableIssueCopies;
use Doctrine\DBAL\Exception\DriverException;
use Symfony\Component\Clock\NativeClock;

require dirname(__DIR__, 3) . '/vendor/autoload.php';

[, $schema, $application, $command] = $arguments = array_map(strval(...), $_SERVER['argv'] ?? []);
$arguments = array_slice($arguments, 4);

$connection = PartyCreationRace::connect($schema, $application);
// Bounds a wait the test does not release; the test fails on the resulting error.
$connection->executeStatement("SET lock_timeout = '10s'");
$manager = ArtistImportIdentityRace::entityManager($connection);
$transaction = PartyCreationRace::transaction($manager, null);
$publications = new PublicationRepository($manager);
$marks = new PageMarkStore($manager);
// None of the writes stores a cover, and of the files on disk they ask only the index.
$covers = new ReflectionClass(IssueCoverStore::class)->newInstanceWithoutConstructor();
$files = new ReflectionClass(LibraryMediaFiles::class)->newInstanceWithoutConstructor();
new ReflectionProperty($files, 'fileIndex')->setValue($files, new LibraryFileIndexRepository($manager));
$filing = new IssueFiling($publications, new ReadingPositionStore($manager), $marks, $files, $covers, new IssueNameParser(), new PublicationTitleKey());

$write = match ($command) {
    'join' => static fn () => new JoinIssuesHandler(new IssueCorrection($publications, $transaction), $publications, $filing)(
        new JoinIssuesCommand(...array_map(PublicId::fromString(...), $arguments)),
    ),
    'bookmark' => static fn () => new SetBookmarkHandler(ReadableIssueCopies::memberWrite($manager, $transaction), $marks, new NativeClock())(
        new SetBookmarkCommand(Uuid::fromString($arguments[0]), PublicId::fromString($arguments[1]), LibraryReadScope::unrestricted(), (int) $arguments[2], null),
    ),
    'change-mark' => static fn () => new ChangeMarkHandler(ReadableIssueCopies::memberWrite($manager, $transaction), $marks, new NativeClock())(
        new ChangeMarkCommand(Uuid::fromString($arguments[0]), PublicId::fromString($arguments[1]), LibraryReadScope::unrestricted(), null, $arguments[2]),
    ),
    'take-path' => static fn () => $transaction->run(static function () use ($publications, $filing, $arguments): void {
        [$library, $hash, $former, $path] = $arguments;
        $publications->lockLibrary(Uuid::fromString($library));
        $filing->file(Uuid::fromString($library), new PreparedIssueFile(new DiscoveredFile($path, basename($path), 'pdf', 1000, 1_798_500_000, $hash), [$former]));
    }),
    default => throw new InvalidArgumentException('Unknown command: ' . $command),
};

try {
    $write();
    $outcome = ['done' => true];
} catch (DriverException $failure) {
    $outcome = ['failed' => $failure->getSQLState() . ' ' . $failure->getMessage()];
}

echo json_encode($outcome, JSON_THROW_ON_ERROR);
