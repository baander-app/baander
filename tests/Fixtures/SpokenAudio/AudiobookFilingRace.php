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
use App\SpokenAudio\Domain\Service\BookDescriber;
use App\SpokenAudio\Domain\Service\BookGrouping;
use App\SpokenAudio\Domain\Service\FileMatching;
use App\SpokenAudio\Domain\Service\PlayingOrder;
use App\SpokenAudio\Domain\ValueObject\AudioCondition;
use App\SpokenAudio\Domain\ValueObject\AudioFileContents;
use App\SpokenAudio\Domain\ValueObject\AudioTags;
use App\SpokenAudio\Infrastructure\Doctrine\Repository\AudiobookRepository;
use App\Tests\Fixtures\Party\PartyCreationRace;
use Doctrine\ORM\EntityManager;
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
        // The filing asks the file index alone, so nothing else of the library's files is built.
        $files = new ReflectionClass(LibraryMediaFiles::class)->newInstanceWithoutConstructor();
        new ReflectionClass(LibraryMediaFiles::class)->getProperty('fileIndex')->setValue($files, new LibraryFileIndexRepository($manager));
        $filing = new BookFiling($books, $files, new FileMatching(), new BookShelves($books, $files, new BookGrouping(), new PlayingOrder(), new BookDescriber()));
        $prepared = array_map(static fn (string $path, int $index): PreparedAudioFile => new PreparedAudioFile(
            new DiscoveredFile(self::ROOT . $path, $path, 'mp3', 1000, 0, "hash {$path}"),
            new ReadAudioFile(new AudioFileContents(AudioCondition::Readable, "audio {$path}", 60_000, tags: new AudioTags(album: 'Salt Road', track: $index + 1))),
        ), self::paths($disc), [0, 1]);

        PartyCreationRace::transaction($manager, $beforeCommit)->run(static function () use ($books, $filing, $libraryId, $prepared): void {
            $books->lockLibrary($libraryId);
            $filing->import($libraryId, new PreparedBooks($prepared, [], []));
        });
    }
}
