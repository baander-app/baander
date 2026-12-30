<?php

declare(strict_types=1);

namespace App\Tests\Integration\SpokenAudio;

use App\Catalog\Application\CommandHandler\FilesDiscoveredHandler;
use App\Library\Application\AudiobookScanner;
use App\Library\Application\Message\DiscoveredFile;
use App\Library\Application\Message\FilesDiscovered;
use App\Library\Application\Port\DirectoryScannerPortInterface;
use App\Library\Domain\Model\Library;
use App\Library\Domain\Repository\LibraryFileIndexRepositoryInterface;
use App\Library\Domain\Repository\LibraryRepositoryInterface;
use App\Library\Domain\ValueObject\LibraryPath;
use App\Library\Domain\ValueObject\LibrarySlug;
use App\Library\Domain\ValueObject\LibraryType;
use App\Shared\Application\JobCancelledException;
use App\Shared\Application\Port\JobCancellationCheckpointInterface;
use App\Shared\Application\Port\TransactionPortInterface;
use App\Shared\Domain\Event\Outbox\RelayOutboxCommand;
use App\Shared\Domain\Event\Outbox\RelayOutboxHandler;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\FilesystemType;
use App\SpokenAudio\Application\Command\BookChange;
use App\SpokenAudio\Application\Command\CorrectBookCommand;
use App\SpokenAudio\Application\Command\JoinBooksCommand;
use App\SpokenAudio\Application\Command\SplitBookCommand;
use App\SpokenAudio\Application\DTO\FiledBooks;
use App\SpokenAudio\Application\DTO\PreparedAudioFile;
use App\SpokenAudio\Application\DTO\PreparedBooks;
use App\SpokenAudio\Application\DTO\ReadAudioFile;
use App\SpokenAudio\Application\Port\AudiobookCatalogReadInterface;
use App\SpokenAudio\Application\Port\AudioFileReaderInterface;
use App\SpokenAudio\Application\Port\BookSidecarsInterface;
use App\SpokenAudio\Application\Service\BookFiling;
use App\SpokenAudio\Application\Service\BookFolders;
use App\SpokenAudio\Domain\Repository\AudiobookRepositoryInterface;
use App\SpokenAudio\Domain\ValueObject\BookFacts;
use App\SpokenAudio\Domain\ValueObject\Chapter;
use App\Tests\Fixtures\Library\ImportsBehindTheScan;
use App\Tests\Fixtures\Messaging\CancelAtCheckpoint;
use App\Tests\Fixtures\SpokenAudio\SpokenMp3;
use App\Transcode\Application\Exception\MediaProbeTimeoutException;
use App\Transcode\Application\Port\Sound\AudioDigestPort;
use Closure;
use Doctrine\DBAL\Connection;
use Psr\Log\NullLogger;
use RuntimeException;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Throwable;

/** Scans folders with small audio files and imports what the scan published. */
final class AudiobookImportTest extends KernelTestCase
{
    private string $root;
    private Library $library;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->root = sys_get_temp_dir() . '/baander-audiobooks-' . (random_bytes(4) |> bin2hex(...));
        $this->library = $this->libraryAt($this->root);
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove([$this->root, $this->root . '.away', $this->root . '-second']);
        parent::tearDown();
    }

    public function testDiscFoldersAreOneBookWithItsFilesInOrder(): void
    {
        foreach ([1, 2] as $disc) {
            foreach ([1, 2, 10] as $track) {
                $this->mp3("Nora Ellis/Salt Road/CD{$disc}/{$track}.mp3", "{$disc}-{$track}", ['album' => 'Salt Road', 'artist' => 'Nora Ellis', 'track' => $track]);
            }
        }

        self::assertCount(1, $this->scanAndImport());

        self::assertSame(
            [['title' => 'Salt Road', 'authors' => ['Nora Ellis'], 'narrators' => [], 'series' => null, 'place' => null, 'length' => 6 * 2400, 'files' => [
                'Nora Ellis/Salt Road/CD1/1.mp3', 'Nora Ellis/Salt Road/CD1/2.mp3', 'Nora Ellis/Salt Road/CD1/10.mp3',
                'Nora Ellis/Salt Road/CD2/1.mp3', 'Nora Ellis/Salt Road/CD2/2.mp3', 'Nora Ellis/Salt Road/CD2/10.mp3',
            ]]],
            $this->books(),
        );
        foreach (['albums', 'artists', 'genres', 'songs'] as $table) {
            self::assertSame(0, $this->connection()->fetchOne("SELECT count(*) FROM {$table}"), "The import adds nothing to {$table}.");
        }
    }

    public function testFoldersOfASeriesAndALooseFileAreBooksOfTheirOwn(): void
    {
        $this->mp3('Nora Ellis/Tides/1 - Salt Road {Ian Reed}/01.mp3', 'a');
        $this->mp3('Nora Ellis/Tides/2 - Winter Letters/01.mp3', 'b');
        $this->mp3('Nora Ellis/Tides/The Stone Pier.mp3', 'c');

        // The loose file is named otherwise once the folders beside it are known, whatever comes first.
        foreach (array_reverse($this->scan()) as $message) {
            $this->import($message);
        }

        self::assertSame(
            [
                ['Salt Road', ['Nora Ellis'], ['Ian Reed'], 'Tides', '1'],
                ['The Stone Pier', ['Nora Ellis'], [], 'Tides', null],
                ['Winter Letters', ['Nora Ellis'], [], 'Tides', '2'],
            ],
            array_map(static fn (array $book): array => array_slice(array_values($book), 0, 5), $this->books()),
        );
    }

    public function testAScanOfUnchangedFilesWritesNothing(): void
    {
        $this->mp3('Salt Road/01.mp3', 'a', ['album' => 'Salt Road'], picture: self::picture());
        $this->mp3('Salt Road/02.mp3', 'b', ['album' => 'Salt Road']);
        $this->file('Salt Road/desc.txt', 'A road of salt.');
        $this->scanAndImport();
        $before = $this->rows();

        self::assertSame([], $this->scan());
        $this->scanAndImport(rescan: true);

        self::assertSame($before, $this->rows());
    }

    public function testARenamedFolderKeepsTheBookAlsoWhenItsFilesWereRetagged(): void
    {
        $this->keepAnotherBook();
        foreach ([1, 2, 3] as $track) {
            $this->mp3("Salt Raod/0{$track}.mp3", "part {$track}", ['album' => 'Salt Raod', 'track' => $track]);
        }
        $this->scanAndImport();
        $before = $this->filesByAudio();
        $book = $this->bookOf('part 1');

        new Filesystem()->remove($this->root . '/Salt Raod');
        foreach ([1, 2, 3] as $track) {
            $this->mp3("Nora Ellis/Salt Road/Chapter {$track}.mp3", "part {$track}", ['album' => 'Salt Road', 'artist' => 'Nora Ellis', 'track' => $track]);
        }
        $this->scanAndImport();

        self::assertSame($book, $this->bookOf('part 1'));
        self::assertSame($before, $this->filesByAudio());
        self::assertSame([['Salt Road', ['Nora Ellis']]], array_map(static fn (array $book): array => [$book['title'], $book['authors']], $this->books()));
    }

    public function testANewFirstPartMovesAllOthersOnAndKeepsWhatEachFileIs(): void
    {
        foreach ([1, 2, 3] as $track) {
            $this->mp3("Salt Road/Part {$track}.mp3", "part {$track}", ['album' => 'Salt Road', 'track' => $track]);
        }
        $this->scanAndImport();
        $before = $this->filesByAudio();
        $book = $this->bookOf('part 1');

        $this->mp3('Salt Road/Part 1.mp3', 'foreword', ['album' => 'Salt Road', 'track' => 1]);
        foreach ([1, 2, 3] as $track) {
            $this->mp3('Salt Road/Part ' . ($track + 1) . '.mp3', "part {$track}", ['album' => 'Salt Road', 'track' => $track + 1]);
        }
        $this->scanAndImport();

        self::assertSame($book, $this->bookOf('part 1'));
        $after = $this->filesByAudio();
        self::assertSame($before, array_intersect_key($after, $before));
        self::assertCount(4, $after);
        self::assertSame(['Salt Road/Part 1.mp3', 'Salt Road/Part 2.mp3', 'Salt Road/Part 3.mp3', 'Salt Road/Part 4.mp3'], $this->books()[0]['files']);
        self::assertSame(4 * 2400, $this->books()[0]['length']);
    }

    public function testAPositionFollowsItsFileThroughARenameNewTagsAndANewFirstPart(): void
    {
        $this->keepAnotherBook();
        foreach ([1, 2, 3] as $track) {
            $this->mp3("Salt Raod/0{$track}.mp3", "part {$track}", ['album' => 'Salt Raod', 'track' => $track]);
        }
        $this->scanAndImport();
        $before = $this->position('Salt Raod/02.mp3', 700, 3100);

        new Filesystem()->remove($this->root . '/Salt Raod');
        $this->mp3('Nora Ellis/Salt Road/Chapter 1.mp3', 'foreword', ['album' => 'Salt Road', 'track' => 1], 1200);
        foreach ([1, 2, 3] as $track) {
            $this->mp3('Nora Ellis/Salt Road/Chapter ' . ($track + 1) . '.mp3', "part {$track}", ['album' => 'Salt Road', 'track' => $track + 1]);
        }
        $this->scanAndImport();

        self::assertEquals(['time_ms' => 4300] + $before, $this->storedPosition());
    }

    public function testATagThatMakesTwoBooksOneKeepsThePlaceInTheSecond(): void
    {
        $this->mp3('Salt Road/1.mp3', 'one', ['album' => 'Salt Road', 'track' => 1]);
        $this->mp3('Salt Road/2.mp3', 'two', ['album' => 'Salt Road, Part Two', 'track' => 2]);
        $this->scanAndImport();
        self::assertCount(2, $this->books());
        $before = $this->position('Salt Road/2.mp3', 700, 700);

        $this->mp3('Salt Road/2.mp3', 'two', ['album' => 'Salt Road', 'track' => 2]);
        $this->scanAndImport();

        self::assertCount(1, $this->books());
        $after = $this->storedPosition();
        self::assertSame([$before['audiobook_file_id'], 700, 3100], [$after['audiobook_file_id'], $after['offset_ms'], $after['time_ms']]);
        self::assertSame($this->bookOf('two'), $after['audiobook_id']);
    }

    public function testBooksThatSwapTheirFoldersStayWhatTheyAreAlsoWhenTheImportFollowsTheScanClosely(): void
    {
        $this->taggedBooks(['X' => 'a', 'Y' => 'b']);
        $this->scanAndImport();
        $before = $this->filesByAudio();
        $position = $this->position('X/02.mp3', 700, 3100);

        $this->move(['X' => 'swap', 'Y' => 'X', 'swap' => 'Y']);
        $this->scanAndImportAtOnce();

        self::assertSame($before, $this->filesByAudio());
        self::assertSame($position, $this->storedPosition());
        self::assertSame([['Book a', ['Y/01.mp3', 'Y/02.mp3']], ['Book b', ['X/01.mp3', 'X/02.mp3']]], $this->titlesAndFiles());
    }

    public function testANewBookThatPushesTheOthersOnByAFolderTakesNothingFromThem(): void
    {
        $this->taggedBooks(['Book 1' => 'a', 'Book 2' => 'b']);
        $this->scanAndImport();
        $before = $this->filesByAudio();
        $position = $this->position('Book 1/01.mp3', 700, 700);

        $this->move(['Book 2' => 'Book 3', 'Book 1' => 'Book 2']);
        $this->taggedBooks(['Book 1' => 'p']);
        $this->scanAndImportAtOnce();

        self::assertSame($before, array_intersect_key($this->filesByAudio(), $before));
        self::assertSame($position, $this->storedPosition());
        self::assertSame(
            [['Book a', ['Book 2/01.mp3', 'Book 2/02.mp3']], ['Book b', ['Book 3/01.mp3', 'Book 3/02.mp3']], ['Book p', ['Book 1/01.mp3', 'Book 1/02.mp3']]],
            $this->titlesAndFiles(),
        );
    }

    /** The file index knows the digests of the files with their new tags only, so it cannot tell where the old ones went. */
    public function testBooksThatSwapTheirFoldersAndGetNewTagsStayWhatTheyAre(): void
    {
        $this->taggedBooks(['X' => 'a', 'Y' => 'b']);
        $this->scanAndImport();
        $before = $this->filesByAudio();
        $position = $this->position('X/02.mp3', 700, 3100);

        $this->taggedBooks(['X' => 'b', 'Y' => 'a'], ['artist' => 'Nora Ellis']);
        $this->scanAndImport();

        self::assertSame($before, $this->filesByAudio());
        self::assertSame($position, $this->storedPosition());
    }

    public function testANewBookThatPushesARetaggedOneOnTakesNothingFromIt(): void
    {
        $this->taggedBooks(['Book 1' => 'a']);
        $this->scanAndImport();
        $before = $this->filesByAudio();
        $position = $this->position('Book 1/01.mp3', 700, 700);

        $this->taggedBooks(['Book 2' => 'a'], ['artist' => 'Nora Ellis']);
        $this->taggedBooks(['Book 1' => 'p']);
        $this->scanAndImport();

        self::assertSame($before, array_intersect_key($this->filesByAudio(), $before));
        self::assertSame($position, $this->storedPosition());
    }

    public function testAnotherRecordingInPlaceOfAFileKeepsTheBookAndThePlaceInIt(): void
    {
        $this->taggedBooks(['X' => 'a', 'Y' => 'b']);
        $this->scanAndImport();
        $book = $this->bookOf('a1');
        $position = $this->position('X/02.mp3', 700, 3100);

        $this->mp3('X/02.mp3', 'a2 again', ['album' => 'Book a']);
        $this->mp3('New/01.mp3', 'n1', ['album' => 'Book n']);
        $this->scanAndImportAtOnce();

        self::assertSame($book, $this->bookOf('a2 again'));
        self::assertSame($position, $this->storedPosition());
    }

    /** A folder with many files is published in parts, and its files can move on from one part into the next. */
    public function testAFileThatMovedIntoTheNextPartOfItsFolderStaysWhatItIs(): void
    {
        foreach (range(1, 4) as $track) {
            $this->mp3("Tales/0{$track}.mp3", "part {$track}", ['album' => 'Tales', 'track' => $track]);
        }
        $this->scanAndImport();
        $before = $this->filesByAudio();
        $position = $this->position('Tales/02.mp3', 700, 3100);

        $this->mp3('Tales/01.mp3', 'foreword', ['album' => 'Tales', 'track' => 1]);
        foreach (range(1, 4) as $track) {
            $this->mp3('Tales/0' . ($track + 1) . '.mp3', "part {$track}", ['album' => 'Tales', 'track' => $track + 1]);
        }
        [$message] = $this->scan();
        $files = $message->files;
        usort($files, static fn (DiscoveredFile $a, DiscoveredFile $b): int => strcmp($a->absolutePath, $b->absolutePath));
        foreach ([array_slice($files, 0, 2), array_slice($files, 2)] as $part) {
            $this->import(new FilesDiscovered($message->libraryId, $message->libraryType, $message->directory, $part));
        }

        self::assertSame($before, array_intersect_key($this->filesByAudio(), $before));
        self::assertEquals(['time_ms' => 5500] + $position, $this->storedPosition());
        self::assertCount(1, $this->books());
    }

    public function testAScanThatWasCancelledBeforeItPublishedIsMadeUpForByTheNextOne(): void
    {
        $this->taggedBooks(['X' => 'a', 'Y' => 'b']);

        try {
            // Two folders are hashed, and the first of them is published.
            $this->scanWith(new CancelAtCheckpoint(passes: 3), static fn (): null => null);
            self::fail('The scan is cancelled.');
        } catch (JobCancelledException) {
        }

        self::assertCount(1, $this->scan());
    }

    public function testAFolderThatIsNamedByANumberAloneHoldsABook(): void
    {
        $this->mp3('1984/01.mp3', 'a');
        $this->mp3('300/01.mp3', 'b');
        $this->mp3('Loose.mp3', 'c');

        $this->scanAndImport();

        self::assertSame([['1984', ['1984/01.mp3']], ['300', ['300/01.mp3']], ['Loose', ['Loose.mp3']]], $this->titlesAndFiles());
    }

    public function testFilesWhoseNamesWereSwappedStayWhatTheyAre(): void
    {
        $this->mp3('Salt Road/A.mp3', 'one', ['album' => 'Salt Road']);
        $this->mp3('Salt Road/B.mp3', 'two', ['album' => 'Salt Road']);
        $this->scanAndImport();
        $before = $this->connection()->fetchAllKeyValue('SELECT id, relative_path FROM audiobook_files ORDER BY relative_path');

        $this->mp3('Salt Road/A.mp3', 'two', ['album' => 'Salt Road']);
        $this->mp3('Salt Road/B.mp3', 'one', ['album' => 'Salt Road']);
        $this->scanAndImport();

        self::assertSame(array_combine(array_keys($before), array_reverse($before)), $this->connection()->fetchAllKeyValue('SELECT id, relative_path FROM audiobook_files ORDER BY relative_path DESC'));
    }

    public function testAnotherBookInTheFolderLeavesTheFirstOneAlone(): void
    {
        $this->mp3('Nora Ellis/First.mp3', 'one', ['album' => 'Salt Road'], 4800);
        $this->scanAndImport();
        [$first] = $this->column('SELECT id FROM audiobooks');

        $this->mp3('Nora Ellis/Second.mp3', 'two', ['album' => 'Winter Letters']);
        $this->scanAndImport();

        self::assertSame(['Salt Road', 'Winter Letters'], array_column($this->books(), 'title'));
        self::assertSame([['Salt Road', 4800]], $this->connection()->fetchAllNumeric('SELECT title, length_ms FROM audiobooks WHERE id = ?', [$first]));
    }

    public function testACopiedFolderIsAnotherBookAndLeavesTheFilesOfTheFirstAlone(): void
    {
        $this->mp3('Salt Road/01.mp3', 'one', ['album' => 'Salt Road']);
        $this->mp3('Salt Road/02.mp3', 'two', ['album' => 'Salt Road']);
        $this->scanAndImport();
        $before = $this->rows();

        new Filesystem()->mirror($this->root . '/Salt Road', $this->root . '/Backup');
        $this->scanAndImport();

        self::assertCount(2, $this->books());
        $after = $this->rows();
        foreach ($before as $table => $rows) {
            self::assertSame($rows, array_intersect_key($after[$table], $rows), $table);
        }
    }

    public function testOneBookInTwoLibrariesIsTwoBooks(): void
    {
        $this->mp3('Salt Road/01.mp3', 'one', ['album' => 'Salt Road']);
        $this->scanAndImport();
        $second = $this->libraryAt($this->root . '-second');
        new Filesystem()->mirror($this->root, $this->root . '-second');

        $this->scanAndImport(library: $second);

        self::assertCount(2, $this->books());
        self::assertSame([1, 1], $this->column('SELECT count(*) FROM audiobook_files GROUP BY library_id'));
    }

    public function testFilesThatWereSortedIntoTwoFoldersBecomeTwoBooks(): void
    {
        foreach (range(1, 5) as $track) {
            $this->mp3("Mixed/0{$track}.mp3", "part {$track}", ['album' => 'Mixed', 'track' => $track]);
        }
        $this->scanAndImport();
        $book = $this->bookOf('part 1');

        foreach ([4, 5] as $track) {
            new Filesystem()->remove($this->root . "/Mixed/0{$track}.mp3");
            $this->mp3("Winter Letters/0{$track}.mp3", "part {$track}", ['album' => 'Winter Letters', 'track' => $track]);
        }
        $this->scanAndImport();

        self::assertSame([['Mixed', 3], ['Winter Letters', 2]], array_map(static fn (array $book): array => [$book['title'], count($book['files'])], $this->books()));
        self::assertSame('Mixed', $this->connection()->fetchOne('SELECT title FROM audiobooks WHERE id = ?', [$book]), 'The folder with most of the files keeps the book.');
        self::assertSame(5, $this->connection()->fetchOne('SELECT count(*) FROM audiobook_files'));
    }

    public function testANewPartMakesTheBookLongerAndLeavesTheOtherFilesAlone(): void
    {
        foreach (range(1, 3) as $track) {
            $this->mp3("Salt Road/0{$track}.mp3", "part {$track}", ['album' => 'Salt Road', 'track' => $track]);
        }
        $this->scanAndImport();
        $before = $this->rows()['files'];

        $this->mp3('Salt Road/04.mp3', 'part 4', ['album' => 'Salt Road', 'track' => 4], 4800);
        $this->scanAndImport();

        self::assertSame(3 * 2400 + 4800, $this->books()[0]['length']);
        self::assertSame($before, array_intersect_key($this->rows()['files'], $before));
    }

    public function testOneFileInPlaceOfAllPartsKeepsTheBook(): void
    {
        $this->keepAnotherBook();
        foreach (range(1, 3) as $track) {
            $this->mp3("Salt Road/0{$track}.mp3", "part {$track}", ['album' => 'Salt Road', 'track' => $track]);
        }
        $this->scanAndImport();
        $book = $this->bookOf('part 1');

        foreach (range(1, 3) as $track) {
            new Filesystem()->remove($this->root . "/Salt Road/0{$track}.mp3");
        }
        $this->mp3('Salt Road/Salt Road.mp3', 'whole', ['album' => 'Salt Road'], 7200);
        $this->scanAndImport();

        self::assertSame($book, $this->bookOf('whole'));
        self::assertSame([7200, ['Salt Road/Salt Road.mp3']], [$this->books()[0]['length'], $this->books()[0]['files']]);
    }

    public function testATitleInTwoFoldersIsTwoBooks(): void
    {
        $this->mp3('Nora Ellis/Collected Tales/01.mp3', 'one', ['album' => 'Collected Tales', 'artist' => 'Nora Ellis']);
        $this->mp3('Ole Hav/Collected Tales/01.mp3', 'two', ['album' => 'Collected Tales', 'artist' => 'Ole Hav']);

        $this->scanAndImport();

        self::assertSame([['Nora Ellis'], ['Ole Hav']], array_column($this->books(), 'authors'));
    }

    public function testAFileThatCannotBePlayedIsKeptWithAReasonAndReadAgainByARescan(): void
    {
        $this->mp3('Salt Road/Part 1.mp3', 'one', ['album' => 'Salt Road', 'track' => 1]);
        $this->file('Salt Road/Part 2.mp3', 'no audio at all');
        $this->file('Salt Road/Part 3.mp3', self::picture());
        $this->scanAndImport();

        self::assertSame(['readable', 'damaged', 'unsupported'], $this->column('SELECT condition FROM audiobook_files ORDER BY path'));
        self::assertSame([['Salt Road', ['Salt Road/Part 1.mp3']]], array_map(static fn (array $book): array => [$book['title'], $book['files']], $this->books()));
        $before = $this->rows();
        $this->scanAndImport(rescan: true);
        self::assertSame($before, $this->rows());

        $this->mp3('Salt Road/Part 2.mp3', 'two', ['album' => 'Salt Road', 'track' => 2]);
        $this->scanAndImport();

        self::assertSame(['Salt Road/Part 1.mp3', 'Salt Road/Part 2.mp3'], $this->books()[0]['files']);
    }

    public function testABookWhoseFolderWentAndCameBackIsTheSame(): void
    {
        $this->keepAnotherBook();
        $this->mp3('Salt Road/01.mp3', 'one', ['album' => 'Salt Road']);
        $this->scanAndImport();
        $before = $this->rows();

        new Filesystem()->rename($this->root . '/Salt Road', $this->root . '.away');
        $this->scanAndImport();
        self::assertSame($before, $this->rows());
        new Filesystem()->rename($this->root . '.away', $this->root . '/Salt Road');
        $this->scanAndImport();

        self::assertSame($before, $this->rows());
    }

    public function testTheCoverComesFromTheFolderAndThenFromTheFirstFileThatHasOne(): void
    {
        $this->mp3('Salt Road/01.mp3', 'one', ['album' => 'Salt Road']);
        $this->mp3('Salt Road/02.mp3', 'two', ['album' => 'Salt Road'], picture: self::picture(100));
        $this->scanAndImport();
        [$embedded] = $this->column('SELECT cover_image_id FROM audiobooks');
        self::assertNotNull($embedded);

        $this->file('Salt Road/cover.jpg', self::picture(250));
        $this->scanAndImport();

        [$chosen] = $this->column('SELECT cover_image_id FROM audiobooks');
        self::assertNotNull($chosen);
        self::assertSame([$chosen], $this->column("SELECT id FROM images WHERE imageable_type = 'audiobook'"), 'The former cover is gone.');

        new Filesystem()->remove($this->root . '/Salt Road/cover.jpg');
        $this->mp3('Salt Road/03.mp3', 'three', ['album' => 'Salt Road']);
        $this->scanAndImport();
        self::assertNotContains($chosen, $this->column('SELECT cover_image_id FROM audiobooks'));
        self::assertSame(1, $this->connection()->fetchOne('SELECT count(cover_image_id) FROM audiobooks'));
    }

    public function testFilesBesideTheAudioDescribeTheBookAlsoWhenTheyArriveLater(): void
    {
        $this->mp3('Salt Rd/01.mp3', 'one', ['album' => 'Salt Rd', 'artist' => 'N. Ellis']);
        $this->scanAndImport();

        $this->file('Salt Rd/metadata.json', json_encode(['title' => 'Salt Road', 'authors' => ['Nora Ellis'], 'series' => ['Tides #2.5'], 'publishedYear' => '2004', 'description' => '<p>A road.</p>'], JSON_THROW_ON_ERROR));
        $this->file('Salt Rd/reader.txt', "Ian Reed\n");
        $this->scanAndImport();
        $this->mp3('Salt Rd/02.mp3', 'two', ['album' => 'Salt Rd', 'artist' => 'N. Ellis']);
        $this->scanAndImport();

        self::assertSame(
            [['title' => 'Salt Road', 'authors' => ['Nora Ellis'], 'narrators' => ['Ian Reed'], 'series' => 'Tides', 'place' => '2.5', 'length' => 4800, 'files' => ['Salt Rd/01.mp3', 'Salt Rd/02.mp3']]],
            $this->books(),
        );
        self::assertSame([[2004, 'A road.']], $this->connection()->fetchAllNumeric('SELECT published_year, description FROM audiobooks'));
    }

    public function testChaptersComeFromACueSheetAlsoWhenItArrivesLater(): void
    {
        $this->mp3('Salt Road/Salt Road.mp3', 'one', ['album' => 'Salt Road'], 12000);
        $this->scanAndImport();
        self::assertSame([], $this->chapters());

        $this->file('Salt Road/Salt Road.cue', "FILE \"Salt Road.mp3\" MP3\n  TRACK 01 AUDIO\n    TITLE \"Arrival\"\n    INDEX 01 00:00:00\n  TRACK 02 AUDIO\n    TITLE \"Winter\"\n    INDEX 01 00:05:00\n");
        $this->scanAndImport();

        self::assertSame([['Arrival', 0, 5000], ['Winter', 5000, 12000]], $this->chapters());
    }

    public function testAFullRescanReadsANewCueSheet(): void
    {
        $this->mp3('Salt Road/Salt Road.mp3', 'one', ['album' => 'Salt Road'], 12000);
        $this->scanAndImport();

        $this->file('Salt Road/Salt Road.cue', "FILE \"Salt Road.mp3\" MP3\n  TRACK 01 AUDIO\n    TITLE \"Arrival\"\n    INDEX 01 00:00:00\n");
        $this->scanAndImport(rescan: true);

        self::assertSame([['Arrival', 0, 12000]], $this->chapters());
    }

    public function testAnotherEditionInPlaceOfAllFilesTakesWhatLiesBesideThem(): void
    {
        $this->keepAnotherBook();
        $this->mp3('Dune/01.mp3', 'one', ['album' => 'Dune']);
        $this->mp3('Dune/02.mp3', 'two', ['album' => 'Dune']);
        $this->file('Dune/metadata.json', json_encode(['title' => 'Dune', 'authors' => ['Nora Ellis']], JSON_THROW_ON_ERROR));
        $this->file('Dune/cover.jpg', self::picture());
        $this->scanAndImport();

        new Filesystem()->remove([$this->root . '/Dune/01.mp3', $this->root . '/Dune/02.mp3']);
        $this->mp3('Dune/Dune.mp3', 'whole', ['album' => 'Dune (Unabridged)'], 7200);
        $this->scanAndImport();

        $edition = $this->connection()->fetchAssociative('SELECT title, authors, cover_image_id IS NOT NULL AS has_cover FROM audiobooks WHERE id = ?', [$this->bookOf('whole')]);
        self::assertSame(['title' => 'Dune', 'authors' => '["Nora Ellis"]', 'has_cover' => true], $edition);
    }

    public function testABookThatSharedItsFolderForAWhileGetsItsDetailsBack(): void
    {
        $this->mp3('Dune/Dune.mp3', 'one', ['album' => 'Dune']);
        $this->file('Dune/metadata.json', json_encode(['title' => 'Dune', 'authors' => ['Nora Ellis'], 'series' => ['Tides #1']], JSON_THROW_ON_ERROR));
        $this->file('Dune/cover.jpg', self::picture());
        $this->scanAndImport();
        $before = $this->books();

        $this->mp3('Dune/Winter.mp3', 'two', ['album' => 'Winter Letters']);
        $this->scanAndImport();
        self::assertCount(2, $this->books());
        new Filesystem()->mkdir($this->root . '/Winter');
        new Filesystem()->rename($this->root . '/Dune/Winter.mp3', $this->root . '/Winter/Winter.mp3');
        $this->scanAndImport();

        self::assertSame($before[0], $this->books()[0]);
        self::assertSame([['Dune', true], ['Winter Letters', false]], $this->connection()->fetchAllNumeric('SELECT title, cover_image_id IS NOT NULL FROM audiobooks ORDER BY title'));
    }

    public function testEndlessTextsAndImpossibleTimesAreCutSoThatTheBooksBesideThemAreImported(): void
    {
        $words = array_map(static fn (int $number): string => hash('xxh3', (string) $number), range(1, 2000)) |> (static fn (array $words): string => implode(' ', $words));
        $this->mp3('Endless.mp3', 'one', ['album' => $words, 'artist' => $words]);
        $this->file('Endless.cue', "FILE \"Endless.mp3\" MP3\n  TRACK 01 AUDIO\n    TITLE \"{$words}\"\n    INDEX 01 00:00:00\n  TRACK 02 AUDIO\n    INDEX 01 153722867280913:00:00\n");
        $this->mp3('Salt Road.mp3', 'two', ['album' => 'Salt Road']);
        $this->mp3('Winter/01.mp3', 'three', ['album' => 'Winter']);
        $this->file('Winter/metadata.json', json_encode(['title' => $words, 'description' => $words], JSON_THROW_ON_ERROR));

        $this->scanAndImport();

        self::assertSame(
            [['Endless.mp3', 500, 500, null], ['Salt Road.mp3', 9, null, null], ['Winter/01.mp3', 500, null, 20_000]],
            $this->connection()->fetchAllNumeric(<<<'SQL'
                SELECT file.relative_path, char_length(book.title), char_length(book.authors ->> 0), char_length(book.description)
                FROM audiobooks book JOIN audiobook_files file ON file.book_id = book.id
                ORDER BY file.relative_path
                SQL),
        );
        self::assertSame([[0, 500]], $this->connection()->fetchAllNumeric('SELECT start_ms, char_length(title) FROM audiobook_chapters'));
    }

    public function testAFileThatCannotBeReadInTimeFailsAloneAndIsPublishedAgain(): void
    {
        $this->mp3('Salt Road.mp3', 'one', ['album' => 'Salt Road']);
        $this->mp3('Slow.mp3', 'two', ['album' => 'Slow']);
        [$message] = $this->scan();
        self::assertCount(2, $message->files);
        $reader = self::getContainer()->get(AudioFileReaderInterface::class);
        self::ensureKernelShutdown();
        self::bootKernel();
        $slow = $this->createStub(AudioFileReaderInterface::class);
        $slow->method('read')->willReturnCallback(static fn (string $path, ?string $cueSheet): ReadAudioFile => str_ends_with($path, 'Slow.mp3')
            ? throw new MediaProbeTimeoutException('ffprobe was not done after 60 seconds.')
            : $reader->read($path, $cueSheet));
        self::getContainer()->set(AudioFileReaderInterface::class, $slow);

        try {
            $this->import($message);
            self::fail('The message is delivered again for the file.');
        } catch (RuntimeException $failure) {
            self::assertStringContainsString('Failed to process 1 file(s)', $failure->getMessage());
        }

        self::assertSame([['Salt Road', ['Salt Road.mp3']]], $this->titlesAndFiles());
        self::assertSame(['Slow.mp3'], $this->column("SELECT regexp_replace(path, '.*/', '') FROM library_file_index WHERE import_due_at IS NOT NULL"));
    }

    public function testTheCoverOfABookThatIsGoneIsRemovedAlsoWhenThatOfTheOtherCannotBeRead(): void
    {
        $this->mp3('Salt Road/1.mp3', 'one', ['album' => 'Salt Road'], picture: self::picture(100));
        $this->mp3('Salt Road/2.mp3', 'two', ['album' => 'Winter'], picture: self::picture(200));
        $this->scanAndImport();
        self::assertSame([2], $this->column("SELECT count(*) FROM images WHERE imageable_type = 'audiobook'"));

        $this->mp3('Salt Road/2.mp3', 'two', ['album' => 'Salt Road'], picture: self::picture(200));
        [$message] = $this->scan();
        self::ensureKernelShutdown();
        self::bootKernel();
        $sidecars = $this->createStub(BookSidecarsInterface::class);
        $sidecars->method('describe')->willReturn(new BookFacts());
        $sidecars->method('picture')->willThrowException(new RuntimeException('The drive went away.'));
        self::getContainer()->set(BookSidecarsInterface::class, $sidecars);
        try {
            $this->import($message);
        } catch (Throwable) {
        }

        self::assertCount(1, $this->books());
        self::assertSame([1], $this->column("SELECT count(*) FROM images WHERE imageable_type = 'audiobook'"));
    }

    public function testCorrectionsSurviveANewTagAndARescan(): void
    {
        $this->mp3('Salt Road/01.mp3', 'one', ['album' => 'Salt Road', 'artist' => 'N. Ellis']);
        $this->scanAndImport();
        $this->dispatch(new CorrectBookCommand($this->publicIds()[0], new BookChange(['authors' => ['Nora Ellis']])));

        $this->mp3('Salt Road/01.mp3', 'one', ['album' => 'The Salt Road', 'artist' => 'Ellis']);
        $this->scanAndImport();

        self::assertSame([['The Salt Road', ['Nora Ellis']]], array_map(static fn (array $book): array => [$book['title'], $book['authors']], $this->books()));
    }

    public function testJoinedBooksStayTogetherAndTakeWhatIsNewBesideThem(): void
    {
        $this->mp3('Salt Road A/01.mp3', 'one', ['album' => 'Salt Road A']);
        $this->mp3('Salt Road B/01.mp3', 'two', ['album' => 'Salt Road B']);
        $this->scanAndImport();
        [$first, $second] = $this->publicIds();
        $this->dispatch(new JoinBooksCommand($first, $second));

        $this->mp3('Salt Road B/02.mp3', 'three', ['album' => 'Salt Road B']);
        $this->mp3('Salt Road A/01.mp3', 'one', ['album' => 'Salt Road']);
        $this->scanAndImport(rescan: true);

        self::assertSame([$first->toString()], array_map(static fn (PublicId $id): string => $id->toString(), $this->publicIds()));
        self::assertSame(['Salt Road', ['Salt Road A/01.mp3', 'Salt Road B/01.mp3', 'Salt Road B/02.mp3']], [$this->books()[0]['title'], $this->books()[0]['files']]);
    }

    public function testASplitBookStaysSplitAndANewPartFollowsTheOneBeforeIt(): void
    {
        foreach (range(1, 4) as $track) {
            $this->mp3("Tales/0{$track}.mp3", "part {$track}", ['album' => 'Tales', 'track' => $track]);
        }
        $this->scanAndImport();
        $files = array_map(PublicId::fromString(...), $this->column('SELECT public_id FROM audiobook_files ORDER BY position'));
        $this->dispatch(new SplitBookCommand($this->publicIds()[0], [$files[2], $files[3]]));

        $this->mp3('Tales/05.mp3', 'part 5', ['album' => 'Tales', 'track' => 5]);
        $this->scanAndImport(rescan: true);

        self::assertEqualsCanonicalizing([['Tales/01.mp3', 'Tales/02.mp3'], ['Tales/03.mp3', 'Tales/04.mp3', 'Tales/05.mp3']], array_column($this->books(), 'files'));
    }

    public function testABookThatMovesOutOfAMusicLibraryLeavesNoTraceInMusic(): void
    {
        $music = $this->libraryAt($this->root . '-second', LibraryType::Music);
        $this->file('../' . basename($this->root) . '-second/Band/Song.mp3', SpokenMp3::bytes('song', ['album' => 'Tide Songs', 'title' => 'A Song', 'artist' => 'The Band']));
        $this->file('../' . basename($this->root) . '-second/Salt Road/01.mp3', SpokenMp3::bytes('one', ['album' => 'Salt Road', 'title' => 'Arrival', 'artist' => 'Nora Ellis']));
        $this->scanAndImport(library: $music);
        self::assertSame(['Salt Road', 'Tide Songs'], $this->column('SELECT title FROM albums ORDER BY title'));

        new Filesystem()->rename($this->root . '-second/Salt Road', $this->root . '/Salt Road');
        $this->scanAndImport(library: $music);
        $this->scanAndImport();
        $album = $this->connection()->fetchOne("SELECT public_id FROM albums WHERE title = 'Salt Road'");
        $delete = new CommandTester(new Application(self::$kernel)->find('app:album:delete'));
        self::assertSame(0, $delete->execute(['public-id' => $album, '--force' => true]), $delete->getDisplay());

        self::assertSame(['Salt Road'], array_column($this->books(), 'title'));
        self::assertSame(['Tide Songs'], $this->column('SELECT title FROM albums'));
        self::assertSame(['A Song'], $this->column('SELECT title FROM songs'));
    }

    public function testAnImportThatWasPreparedBeforeAnotherOneWroteAddsNothingTwice(): void
    {
        $this->mp3('Salt Road/CD1/01.mp3', 'one', ['album' => 'Salt Road']);
        [$message] = $this->scan();
        [$file] = $message->files;
        $read = self::getContainer()->get(AudioFileReaderInterface::class)->read($file->absolutePath);
        $this->import($message);
        $before = $this->rows();

        $filed = self::getContainer()->get(TransactionPortInterface::class)->run(function () use ($file, $read): FiledBooks {
            self::getContainer()->get(AudiobookRepositoryInterface::class)->lockLibrary($this->library->getId());

            return self::getContainer()->get(BookFiling::class)->import($this->library->getId(), new PreparedBooks([new PreparedAudioFile($file, $read)], [], []));
        });

        self::assertSame([], $filed->unread);
        self::assertSame($before, $this->rows());
    }

    /**
     * Stores where a member is in a file.
     *
     * @return array<string, mixed>
     */
    private function position(string $path, int $offset, int $time): array
    {
        $member = Uuid::v7()->toString();
        $this->connection()->executeStatement(
            "INSERT INTO users (id, public_id, name, email, password, created_at, updated_at) VALUES (?, ?, 'Member', ?, 'test-only', now(), now())",
            [$member, new PublicId()->toString(), $member . '@baander.app'],
        );
        $this->connection()->executeStatement(
            <<<'SQL'
                INSERT INTO listening_positions (id, user_id, audiobook_id, audiobook_file_id, offset_ms, time_ms, observed_at)
                SELECT ?, ?, book_id, id, ?, ?, now() FROM audiobook_files WHERE relative_path = ?
                SQL,
            [Uuid::v7()->toString(), $member, $offset, $time, $path],
        );

        return $this->storedPosition();
    }

    /**
     * Writes a book of two files with an album tag into each folder.
     *
     * @param array<string, string> $books  what the audio of each folder is made from
     * @param array<string, string> $tags
     */
    private function taggedBooks(array $books, array $tags = []): void
    {
        foreach ($books as $folder => $audio) {
            foreach ([1, 2] as $track) {
                $this->mp3("{$folder}/0{$track}.mp3", $audio . $track, ['album' => "Book {$audio}", 'track' => $track] + $tags);
            }
        }
    }

    /** @param array<string, string> $folders */
    private function move(array $folders): void
    {
        foreach ($folders as $from => $to) {
            new Filesystem()->rename("{$this->root}/{$from}", "{$this->root}/{$to}");
        }
    }

    /** @return list<array{string, list<string>}> */
    private function titlesAndFiles(): array
    {
        return array_map(static fn (array $book): array => [$book['title'], $book['files']], $this->books());
    }

    /** @return array<string, mixed> */
    private function storedPosition(): array
    {
        return $this->connection()->fetchAllAssociative('SELECT * FROM listening_positions')[0];
    }

    /** A library in which no known file is left is not scanned, because its drive may be disconnected. */
    private function keepAnotherBook(): void
    {
        $this->mp3('Another Book/01.mp3', 'another');
    }

    private function libraryAt(string $path, LibraryType $type = LibraryType::Audiobook): Library
    {
        new Filesystem()->mkdir($path);
        $library = Library::create('Audiobooks', new LibrarySlug('audiobooks-' . (random_bytes(4) |> bin2hex(...))), new LibraryPath($path), $type, FilesystemType::Local);
        self::getContainer()->get(LibraryRepositoryInterface::class)->save($library);

        return $library;
    }

    /** @param array<string, string|int> $tags */
    private function mp3(string $name, string $audio, array $tags = [], int $milliseconds = 2400, ?string $picture = null): void
    {
        $this->file($name, SpokenMp3::bytes($audio, $tags, $milliseconds, $picture));
    }

    private function file(string $name, string $contents): void
    {
        new Filesystem()->dumpFile($this->root . '/' . $name, $contents);
    }

    private static function picture(int $red = 200): string
    {
        $image = imagecreatetruecolor(20, 20);
        imagefill($image, 0, 0, (int) imagecolorallocate($image, $red, 20, 20));
        ob_start();
        imagejpeg($image);

        return (string) ob_get_clean();
    }

    /** @return list<FilesDiscovered> */
    private function scanAndImport(bool $rescan = false, ?Library $library = null): array
    {
        $messages = $this->scan($rescan, $library);
        array_walk($messages, $this->import(...));

        return $messages;
    }

    private function import(FilesDiscovered $message): void
    {
        self::getContainer()->get(FilesDiscoveredHandler::class)($message);
    }

    /** Imports what a folder published as soon as the scan goes on to the next one. */
    private function scanAndImportAtOnce(): void
    {
        $imports = new ImportsBehindTheScan($this->library, $this->import(...));
        $this->scanWith($imports, $imports->publish(...));
        $imports->check();
    }

    /** @param Closure(string, list<DiscoveredFile>): mixed $publish */
    private function scanWith(JobCancellationCheckpointInterface $checkpoint, Closure $publish): void
    {
        $container = self::getContainer();
        new AudiobookScanner(
            $container->get(DirectoryScannerPortInterface::class),
            $container->get(LibraryFileIndexRepositoryInterface::class),
            new BookFolders(),
            new NullLogger(),
            $checkpoint,
            $container->get(TransactionPortInterface::class),
        )->scan($this->library, publishDirectory: $publish);
    }

    /** @return list<FilesDiscovered> */
    private function scan(bool $rescan = false, ?Library $library = null): array
    {
        $async = self::getContainer()->get('messenger.transport.async');
        self::assertInstanceOf(InMemoryTransport::class, $async);
        $async->reset();
        $tester = new CommandTester(new Application(self::$kernel)->find('app:library:scan'));
        $slug = ($library ?? $this->library)->getSlug()->toString();
        self::assertSame(0, $tester->execute(['library' => $slug] + ($rescan ? ['--rescan' => true] : [])), $tester->getDisplay());
        self::getContainer()->get(RelayOutboxHandler::class)(new RelayOutboxCommand());

        return array_filter(
            array_map(static fn (Envelope $envelope): object => $envelope->getMessage(), $async->getSent()),
            static fn (object $message): bool => $message instanceof FilesDiscovered,
        ) |> array_values(...);
    }

    private function dispatch(object $command): void
    {
        self::getContainer()->get(MessageBusInterface::class)->dispatch($command);
    }

    /** @return list<PublicId> by title */
    private function publicIds(): array
    {
        return array_map(PublicId::fromString(...), $this->column('SELECT public_id FROM audiobooks ORDER BY title'));
    }

    /** @return list<array{?string, int, int}> of the only book */
    private function chapters(): array
    {
        $book = self::getContainer()->get(AudiobookCatalogReadInterface::class)->book($this->publicIds()[0]);

        return array_map(static fn (Chapter $chapter): array => [$chapter->title, $chapter->start, $chapter->end], $book->chapters ?? []);
    }

    /** @return list<array{title: string, authors: list<string>, narrators: list<string>, series: ?string, place: ?string, length: int, files: list<string>}> by title */
    private function books(): array
    {
        return array_map(
            static fn (array $row): array => [
                ...$row,
                'authors' => json_decode($row['authors'], true),
                'narrators' => json_decode($row['narrators'], true),
                'files' => json_decode($row['files'], true),
            ],
            $this->connection()->fetchAllAssociative(<<<'SQL'
                SELECT book.title, book.authors, book.narrators, book.series, book.series_place AS place, book.length_ms AS length,
                    (SELECT jsonb_agg(file.relative_path ORDER BY file.position) FROM audiobook_files file WHERE file.book_id = book.id AND file.position IS NOT NULL) AS files
                FROM audiobooks book
                WHERE book.title <> 'Another Book'
                ORDER BY book.title, book.authors
                SQL),
        );
    }

    /** @param string $audio what the audio of one of its files was made from */
    private function bookOf(string $audio): string
    {
        $file = $this->root . '.probe.mp3';
        new Filesystem()->dumpFile($file, SpokenMp3::bytes($audio, milliseconds: $audio === 'whole' ? 7200 : 2400));
        $digest = self::getContainer()->get(AudioDigestPort::class)->digest($file, 0);
        new Filesystem()->remove($file);

        return (string) $this->connection()->fetchOne('SELECT book_id FROM audiobook_files WHERE audio_hash = ?', [$digest]);
    }

    /** @return array<string, array{string, string}> file and book ID by the digest of the audio */
    private function filesByAudio(): array
    {
        return array_map(array_values(...), $this->connection()->fetchAllAssociativeIndexed('SELECT audio_hash, id, book_id FROM audiobook_files ORDER BY audio_hash'));
    }

    /** @return array<string, array<string, array<string, mixed>>> every row an import writes, by ID, with its system version */
    private function rows(): array
    {
        return array_map(
            fn (string $table): array => $this->connection()->fetchAllAssociativeIndexed("SELECT id AS key, xmin::text AS version, * FROM $table ORDER BY id"),
            ['books' => 'audiobooks', 'files' => 'audiobook_files', 'images' => 'images'],
        );
    }

    /** @return list<mixed> */
    private function column(string $sql): array
    {
        return $this->connection()->fetchFirstColumn($sql);
    }

    private function connection(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }
}
