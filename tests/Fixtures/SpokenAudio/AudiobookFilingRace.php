<?php

declare(strict_types=1);

namespace App\Tests\Fixtures\SpokenAudio;

use App\Library\Application\Message\DiscoveredFile;
use App\Library\Infrastructure\Doctrine\Repository\LibraryFileIndexRepository;
use App\Library\Infrastructure\Filesystem\LibraryMediaFiles;
use App\Shared\Domain\Model\Uuid;
use App\SpokenAudio\Application\DTO\PreparedAudioFile;
use App\SpokenAudio\Application\DTO\PreparedBooks;
use App\SpokenAudio\Application\DTO\ReadAudioFile;
use App\SpokenAudio\Application\Service\BookFiling;
use App\SpokenAudio\Application\Service\BookShelves;
use App\SpokenAudio\Application\Service\FileRecognition;
use App\SpokenAudio\Application\Service\PositionsOfBooks;
use App\SpokenAudio\Domain\Service\BookDescriber;
use App\SpokenAudio\Domain\Service\BookGrouping;
use App\SpokenAudio\Domain\Service\FileMatching;
use App\SpokenAudio\Domain\Service\PlayingOrder;
use App\SpokenAudio\Domain\Service\PositionTransfer;
use App\SpokenAudio\Domain\ValueObject\AudioCondition;
use App\SpokenAudio\Domain\ValueObject\AudioFileContents;
use App\SpokenAudio\Domain\ValueObject\AudioTags;
use App\SpokenAudio\Infrastructure\Doctrine\ListeningPositionStore;
use App\SpokenAudio\Infrastructure\Doctrine\Repository\AudiobookRepository;
use App\Tests\Fixtures\Party\PartyCreationRace;
use Doctrine\ORM\EntityManager;
use LogicException;
use ReflectionClass;

/** Files one disc of a book with the production services, as an import does after it has read the files. */
final class AudiobookFilingRace
{
    public const string ROOT = '/media/audiobooks/';

    /** @return list<string> below the library's folder */
    public static function paths(int $disc): array
    {
        return ["Salt Road/CD{$disc}/01.mp3", "Salt Road/CD{$disc}/02.mp3"];
    }

    /** @param (callable(): void)|null $beforeCommit */
    public static function file(EntityManager $manager, Uuid $libraryId, int $disc, ?callable $beforeCommit = null): void
    {
        $books = new AudiobookRepository($manager);
        $filing = self::filing($manager);
        $prepared = array_map(static fn (string $path, int $index): PreparedAudioFile => new PreparedAudioFile(
            new DiscoveredFile(self::ROOT . $path, $path, 'mp3', 1000, 0, "hash {$path}"),
            new ReadAudioFile(new AudioFileContents(AudioCondition::Readable, "audio {$path}", 60_000, tags: new AudioTags(album: 'Salt Road', track: $index + 1))),
        ), self::paths($disc), [0, 1]);

        PartyCreationRace::transaction($manager, $beforeCommit)->run(static function () use ($books, $filing, $libraryId, $prepared): void {
            $books->lockLibrary($libraryId);
            $filing->import($libraryId, new PreparedBooks($prepared, [], []));
        });
    }

    /** Files a known file under its new name, as the import of a renamed folder does. */
    public static function move(EntityManager $manager, Uuid $libraryId, string $from, string $to): void
    {
        $books = new AudiobookRepository($manager);
        $filing = self::filing($manager);

        PartyCreationRace::transaction($manager, null)->run(static function () use ($books, $filing, $libraryId, $from, $to): void {
            $books->lockLibrary($libraryId);
            [$known] = $books->findFilesLike($libraryId, [self::ROOT . $from]);
            $found = new DiscoveredFile(self::ROOT . $to, $to, 'mp3', 1000, 0, $known->getHash());
            $filing->import($libraryId, new PreparedBooks([new PreparedAudioFile($found)], [self::ROOT . $from], []));
        });
    }

    /** Joins the second book to the first one, as a correction does. */
    public static function join(EntityManager $manager, Uuid $bookId, Uuid $joinedId): void
    {
        $books = new AudiobookRepository($manager);
        $filing = self::filing($manager);

        PartyCreationRace::transaction($manager, null)->run(static function () use ($books, $filing, $bookId, $joinedId): void {
            $book = $books->find($bookId);
            $joined = $books->find($joinedId);
            if ($book === null || $joined === null) {
                throw new LogicException('Both books are stored before they are joined.');
            }
            $books->lockLibrary($book->getLibraryId());
            $filing->join($book, $joined);
        });
    }

    private static function filing(EntityManager $manager): BookFiling
    {
        $books = new AudiobookRepository($manager);
        // The filing asks the file index alone, so nothing else of the library's files is built.
        $files = new ReflectionClass(LibraryMediaFiles::class)->newInstanceWithoutConstructor();
        new ReflectionClass(LibraryMediaFiles::class)->getProperty('fileIndex')->setValue($files, new LibraryFileIndexRepository($manager));
        $positions = new PositionsOfBooks(new ListeningPositionStore($manager->getConnection()), new PositionTransfer());

        return new BookFiling($books, new FileRecognition($files, new FileMatching()), new BookShelves($books, $files, new BookGrouping(), new PlayingOrder(), new BookDescriber(), $positions));
    }
}
