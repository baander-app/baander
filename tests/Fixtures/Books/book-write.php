<?php

declare(strict_types=1);

/**
 * Runs one write in Books over its own PostgreSQL session, in the schema of the test that started it.
 *
 *     php book-write.php <schema> <application> join <book> <joined book>
 *     php book-write.php <schema> <application> bookmark <member> <book> <character>
 *     php book-write.php <schema> <application> change-mark <member> <mark> <color>
 *     php book-write.php <schema> <application> report <member> <book> <character>
 *     php book-write.php <schema> <application> take-path <library> <hash> <former path> <path>
 */

use App\Activity\Infrastructure\Doctrine\LoveStore;
use App\Books\Application\Command\ChangeMarkCommand;
use App\Books\Application\Command\JoinBooksCommand;
use App\Books\Application\Command\ReportBookPlaceCommand;
use App\Books\Application\Command\SetBookmarkCommand;
use App\Books\Application\CommandHandler\BookCorrection;
use App\Books\Application\CommandHandler\ChangeMarkHandler;
use App\Books\Application\CommandHandler\JoinBooksHandler;
use App\Books\Application\CommandHandler\ReportBookPlaceHandler;
use App\Books\Application\CommandHandler\SetBookmarkHandler;
use App\Books\Application\DTO\BookFileEntry;
use App\Books\Application\Service\BookCoverStore;
use App\Books\Application\Service\BookFiling;
use App\Books\Application\Service\MemberReading;
use App\Books\Infrastructure\Doctrine\BookMarkStore;
use App\Books\Infrastructure\Doctrine\BookPositionStore;
use App\Books\Infrastructure\Doctrine\Repository\BookRepository;
use App\Library\Application\Message\DiscoveredFile;
use App\Library\Infrastructure\Doctrine\Repository\LibraryFileIndexRepository;
use App\Library\Infrastructure\Filesystem\LibraryMediaFiles;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use App\Tests\Fixtures\Books\ReadableBookFiles;
use App\Tests\Fixtures\Catalog\ArtistImportIdentityRace;
use App\Tests\Fixtures\Party\PartyCreationRace;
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
$books = new BookRepository($manager);
$marks = new BookMarkStore($manager);
$positions = new BookPositionStore($manager);
$places = ReadableBookFiles::places();
// None of the writes stores a cover, and of the files on disk they ask only the index.
$covers = new ReflectionClass(BookCoverStore::class)->newInstanceWithoutConstructor();
$files = new ReflectionClass(LibraryMediaFiles::class)->newInstanceWithoutConstructor();
new ReflectionProperty($files, 'fileIndex')->setValue($files, new LibraryFileIndexRepository($manager));
$filing = new BookFiling($books, $positions, $marks, new LoveStore($manager, new NativeClock()), $files, $covers);
$member = static fn (): array => [Uuid::fromString($arguments[0]), PublicId::fromString($arguments[1]), LibraryReadScope::unrestricted()];

$write = match ($command) {
    'join' => static fn () => new JoinBooksHandler(new BookCorrection($books, $transaction), $books, $filing)(
        new JoinBooksCommand(...array_map(PublicId::fromString(...), $arguments)),
    ),
    'bookmark' => static fn () => new SetBookmarkHandler(ReadableBookFiles::memberWrite($manager, $transaction), $marks, $places, new NativeClock())(
        new SetBookmarkCommand(...$member(), section: 1, character: (int) $arguments[2], note: null),
    ),
    'change-mark' => static fn () => new ChangeMarkHandler(ReadableBookFiles::memberWrite($manager, $transaction), $marks, $places, new NativeClock())(
        new ChangeMarkCommand(...$member(), note: null, color: $arguments[2]),
    ),
    'report' => static fn () => new ReportBookPlaceHandler(ReadableBookFiles::memberWrite($manager, $transaction), $positions, $places, new MemberReading($places), new NativeClock())(
        new ReportBookPlaceCommand(...$member(), section: 1, character: (int) $arguments[2], endSection: 1, endCharacter: (int) $arguments[2], observedAt: new DateTimeImmutable()),
    ),
    'take-path' => static fn () => $transaction->run(static function () use ($books, $filing, $arguments): void {
        [$library, $hash, $former, $path] = $arguments;
        $books->lockLibrary(Uuid::fromString($library));
        $filing->file(Uuid::fromString($library), new BookFileEntry(new DiscoveredFile($path, basename($path), 'epub', 1000, 1_798_500_000, $hash), [$former]));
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
