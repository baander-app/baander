<?php

declare(strict_types=1);

namespace App\Tests\Integration\Reading;

use App\Catalog\Application\CommandHandler\FilesDiscoveredHandler;
use App\Library\Application\Message\DiscoveredFile;
use App\Library\Application\Message\FilesDiscovered;
use App\Library\Application\Port\DirectoryScannerPortInterface;
use App\Library\Application\PublicationScanner;
use App\Library\Domain\Model\Library;
use App\Library\Domain\Repository\LibraryFileIndexRepositoryInterface;
use App\Library\Domain\Repository\LibraryRepositoryInterface;
use App\Library\Domain\ValueObject\LibraryPath;
use App\Library\Domain\ValueObject\LibrarySlug;
use App\Library\Domain\ValueObject\LibraryType;
use App\Reading\Application\DTO\FiledIssueFile;
use App\Reading\Application\DTO\IssueFileOutcome;
use App\Reading\Application\DTO\PreparedIssueFile;
use App\Reading\Application\Service\IssueFileReader;
use App\Reading\Application\Service\IssueFiling;
use App\Reading\Domain\Repository\PublicationRepositoryInterface;
use App\Shared\Application\Port\TransactionPortInterface;
use App\Shared\Domain\Event\Outbox\RelayOutboxCommand;
use App\Shared\Domain\Event\Outbox\RelayOutboxHandler;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\FilesystemType;
use App\Tests\Fixtures\Library\ImportsBehindTheScan;
use App\Tests\Fixtures\Pdf\SamplePdf;
use Doctrine\DBAL\Connection;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/** Scans folders with real PDF files and imports what the scan published. */
final class PublicationImportTest extends KernelTestCase
{
    private string $root;
    private Library $library;

    protected function setUp(): void
    {
        self::bootKernel();
        $suffix = random_bytes(4) |> bin2hex(...);
        $this->root = sys_get_temp_dir() . '/baander-publications-' . $suffix;
        new Filesystem()->mkdir($this->root);
        $this->library = Library::create('Magazines', new LibrarySlug('magazines-' . $suffix), new LibraryPath($this->root), LibraryType::Publication, FilesystemType::Local);
        self::getContainer()->get(LibraryRepositoryInterface::class)->save($this->library);
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->root);
        parent::tearDown();
    }

    public function testTwoFilesOfOneIssueBecomeOneIssueThatCarriesTheDateAndTheWeek(): void
    {
        $this->pdf('Sample.Weekly.19.December.2026.DANiSH.WEB.pdf', ['cover', 'an article'], 'santa');
        $this->pdf('SAMPLE.WEEKLY.Week.52.2026.pdf', ['cover', 'an article, scanned again'], 'santa');

        $this->scanAndImport();

        self::assertSame([['title' => 'Sample Weekly', 'issue_date' => '2026-12-19', 'week' => 52, 'year' => 2026, 'copies' => 2]], $this->issues());
    }

    public function testFilesWithAnotherCoverOrAnotherLengthAreOtherIssues(): void
    {
        $this->pdf('The.Daily.17.12.2026.pdf', ['one', 'two'], 'monday');
        $this->pdf('The.Daily.18.12.2026.pdf', ['one', 'two'], 'tuesday');
        $this->pdf('The.Daily.19.12.2026.pdf', ['one', 'two', 'three'], 'tuesday');

        $this->scanAndImport();

        self::assertSame(['2026-12-19', '2026-12-18', '2026-12-17'], array_column($this->issues(), 'issue_date'));
        self::assertSame([1, 1, 1], array_column($this->issues(), 'copies'));
    }

    public function testACopyThatArrivesLaterJoinsItsIssueAndCompletesTheDesignation(): void
    {
        $this->pdf('Sample.Monthly.January.2027.pdf', ['a', 'b'], 'snow');
        $this->scanAndImport();
        $issue = $this->column('SELECT id FROM publication_issues');

        $this->pdf('Sample.Monthly.Nr.398.pdf', ['a', 'b'], 'snow');
        $this->scanAndImport();

        self::assertSame($issue, $this->column('SELECT id FROM publication_issues'));
        self::assertSame(
            ['issue_date' => '2027-01-01', 'date_precision' => 'month', 'number' => 398],
            $this->connection()->fetchAssociative('SELECT issue_date, date_precision, number FROM publication_issues'),
        );
    }

    public function testAScanOfUnchangedFilesWritesNothing(): void
    {
        $this->pdf('Sample.Weekly.Week.52.2026.pdf', ['a'], 'one');
        $this->scanAndImport();
        $before = $this->rows();

        self::assertSame([], $this->scan());
        $this->scanAndImport(rescan: true);

        self::assertSame($before, $this->rows());
    }

    public function testARenamedFileKeepsItsIssueAndTakesWhatTheNewNameSays(): void
    {
        $this->pdf('Sample.Weekly.Week.51.2026.pdf', ['a'], 'one');
        $this->scanAndImport();
        $before = $this->rows();

        new Filesystem()->rename($this->root . '/Sample.Weekly.Week.51.2026.pdf', $this->root . '/2026/Other.Weekly.Week.52.2026.pdf');
        $this->scanAndImport();

        $after = $this->rows();
        self::assertSame(array_column($before['issues'], 'id'), array_column($after['issues'], 'id'));
        self::assertSame([['title' => 'Other Weekly', 'issue_date' => null, 'week' => 52, 'year' => 2026, 'copies' => 1]], $this->issues());
    }

    public function testAReplacedFileKeepsItsIssue(): void
    {
        $this->pdf('Sample.Weekly.Week.52.2026.pdf', ['a'], 'one');
        $this->scanAndImport();
        $issue = $this->column('SELECT id FROM publication_issues');
        $cover = $this->column('SELECT cover_image_id FROM issue_copies');

        $this->pdf('Sample.Weekly.Week.52.2026.pdf', ['a', 'b', 'c'], 'better scan');
        $this->scanAndImport();

        self::assertSame($issue, $this->column('SELECT id FROM publication_issues'));
        self::assertSame([3], $this->column('SELECT page_count FROM issue_copies'));
        self::assertSame(3, (int) $this->connection()->fetchOne('SELECT count(*) FROM issue_page_texts'));
        self::assertNotSame($cover, $this->column('SELECT cover_image_id FROM issue_copies'));
        self::assertSame([], $this->column('SELECT id FROM images WHERE id = ' . $this->connection()->quote($cover[0])), 'The old cover is gone.');
    }

    public function testFilesThatCannotBeReadAreIssuesWithAReasonAndTheOthersImport(): void
    {
        $this->file('Sample.Weekly.Week.50.2026.pdf', SamplePdf::truncated(['a', 'b', 'c']));
        $this->file('Sample.Weekly.Week.51.2026.pdf', SamplePdf::encrypted(['a'], 'secret'));
        $this->pdf('Sample.Weekly.Week.52.2026.pdf', ['a'], 'one');

        $this->scanAndImport();

        self::assertSame(
            ['damaged', 'encrypted', 'readable'],
            $this->column('SELECT copy.condition FROM issue_copies copy ORDER BY copy.path'),
        );
        self::assertCount(3, $this->issues());
        self::assertSame(1, (int) $this->connection()->fetchOne('SELECT count(cover_image_id) FROM issue_copies'));
    }

    public function testAFileWithoutAnIssueInItsNameIsATitleWithOneIssue(): void
    {
        $this->pdf('Collected Essays.pdf', ['a'], 'one');

        $this->scanAndImport();

        self::assertSame([['title' => 'Collected Essays', 'issue_date' => null, 'week' => null, 'year' => null, 'copies' => 1]], $this->issues());
        self::assertSame([false], $this->column('SELECT name_read FROM issue_copies'));
    }

    public function testAnIssueWhoseFilesWentAndCameBackKeepsItsPositionsAndCorrections(): void
    {
        $this->pdf('Sample.Weekly.Week.51.2026.pdf', ['a'], 'one');
        $this->pdf('Sample.Weekly.Week.52.2026.pdf', ['b'], 'two');
        $this->scanAndImport();
        $before = $this->rows();

        new Filesystem()->rename($this->root . '/Sample.Weekly.Week.52.2026.pdf', $this->root . '.away');
        $this->scanAndImport();
        self::assertSame($before, $this->rows());
        new Filesystem()->rename($this->root . '.away', $this->root . '/Sample.Weekly.Week.52.2026.pdf');
        $this->scanAndImport();

        self::assertSame($before, $this->rows());
    }

    public function testTwoIdenticalFilesThatMoveTogetherStayTwoCopies(): void
    {
        $this->pdf('one/Sample.Weekly.Week.52.2026.pdf', ['a'], 'one');
        $this->pdf('one/Sample.Weekly.Week.52.2026 (1).pdf', ['a'], 'one');
        $this->scanAndImport();
        $before = $this->rows();

        new Filesystem()->rename($this->root . '/one', $this->root . '/two');
        $this->scanAndImport();

        self::assertSame(array_column($before['copies'], 'id'), array_column($this->rows()['copies'], 'id'));
        self::assertSame(
            ['two/Sample.Weekly.Week.52.2026 (1).pdf', 'two/Sample.Weekly.Week.52.2026.pdf'],
            $this->column('SELECT relative_path FROM issue_copies ORDER BY relative_path'),
        );
    }

    public function testOneFileThatBecomesTwoIsTheMovedCopyAndANewOne(): void
    {
        $this->pdf('Sample.Weekly.Week.52.2026.pdf', ['a'], 'one');
        $this->scanAndImport();
        $issue = $this->column('SELECT id FROM publication_issues');

        new Filesystem()->copy($this->root . '/Sample.Weekly.Week.52.2026.pdf', $this->root . '/2026/Sample.Weekly.Week.52.2026.pdf');
        new Filesystem()->rename($this->root . '/Sample.Weekly.Week.52.2026.pdf', $this->root . '/2026/Sample.Weekly.Week.52.2026.retail.pdf');
        $this->scanAndImport();

        self::assertSame($issue, $this->column('SELECT id FROM publication_issues'));
        self::assertSame(
            ['2026/Sample.Weekly.Week.52.2026.pdf', '2026/Sample.Weekly.Week.52.2026.retail.pdf'],
            $this->column('SELECT relative_path FROM issue_copies ORDER BY relative_path'),
        );
        self::assertSame([1, 1], $this->column('SELECT count(*) FROM issue_page_texts GROUP BY copy_id'));
    }

    public function testAnIssueFollowsItsFileWhenTodaysTakesItsName(): void
    {
        $this->pdf('The Daily.pdf', ['a'], 'monday');
        $this->scanAndImport();
        [$monday] = $this->column('SELECT id FROM publication_issues');

        new Filesystem()->rename($this->root . '/The Daily.pdf', $this->root . '/The Daily 28.12.2026.pdf');
        $this->pdf('The Daily.pdf', ['b'], 'tuesday');
        $this->scanAndImport();

        self::assertSame(['The Daily 28.12.2026.pdf'], $this->pathsOf($monday));
        self::assertSame(2, $this->connection()->fetchOne('SELECT count(*) FROM publication_issues'));
    }

    public function testIssuesThatSwapTheirFoldersStayWhatTheyAreAlsoWhenTheImportFollowsTheScanClosely(): void
    {
        $this->pdf('Desk/The Daily.pdf', ['a'], 'monday');
        $this->pdf('Shelf/The Daily.pdf', ['b'], 'tuesday');
        $this->scanAndImport();
        $issues = 'SELECT issue_id, relative_path FROM issue_copies ORDER BY relative_path';
        [$monday, $tuesday] = $this->connection()->fetchFirstColumn($issues);

        $this->pdf('Desk/The Daily.pdf', ['b'], 'tuesday');
        $this->pdf('Shelf/The Daily.pdf', ['a'], 'monday');
        $container = self::getContainer();
        $imports = new ImportsBehindTheScan($this->library, $container->get(FilesDiscoveredHandler::class)(...));
        new PublicationScanner(
            $container->get(DirectoryScannerPortInterface::class),
            $container->get(LibraryFileIndexRepositoryInterface::class),
            new NullLogger(),
            $imports,
            $container->get(TransactionPortInterface::class),
        )->scan($this->library, publishDirectory: $imports->publish(...));
        $imports->check();

        self::assertSame([$tuesday => 'Desk/The Daily.pdf', $monday => 'Shelf/The Daily.pdf'], $this->connection()->fetchAllKeyValue($issues));
    }

    public function testAFileOverAnOldNameIsANewIssueWhileACopyKeepsTheOldContents(): void
    {
        $this->pdf('The Daily.pdf', ['a'], 'monday');
        $this->pdf('The Daily 28.12.2026.pdf', ['a'], 'monday');
        $this->scanAndImport();
        [$monday] = $this->column('SELECT id FROM publication_issues');

        $this->pdf('The Daily.pdf', ['b'], 'tuesday');
        $this->scanAndImport();

        self::assertSame(['The Daily 28.12.2026.pdf'], $this->pathsOf($monday));
        self::assertSame(2, $this->connection()->fetchOne('SELECT count(*) FROM publication_issues'));
    }

    public function testIssuesFollowTheirFilesThroughSwappedAndShiftedNames(): void
    {
        foreach (['50', '51', '52'] as $week) {
            $this->pdf("Sample.Weekly.Week.{$week}.2026.pdf", ['the text of ' . $week], $week);
        }
        $this->scanAndImport();
        $issues = $this->connection()->fetchAllKeyValue('SELECT week, id FROM publication_issues');

        $this->renameAll(['50' => '51', '51' => '50']);
        $this->scanAndImport();

        self::assertSame(['Sample.Weekly.Week.51.2026.pdf'], $this->pathsOf($issues[50]));
        self::assertSame(['Sample.Weekly.Week.50.2026.pdf'], $this->pathsOf($issues[51]));

        // Week 52 is overwritten, and each of the others moves on by one.
        $this->renameAll(['51' => '52', '50' => '51']);
        $this->scanAndImport();

        self::assertSame(['Sample.Weekly.Week.52.2026.pdf'], $this->pathsOf($issues[50]));
        self::assertSame(['Sample.Weekly.Week.51.2026.pdf'], $this->pathsOf($issues[51]));
        self::assertSame([], $this->pathsOf($issues[52]));
        self::assertSame(2, $this->connection()->fetchOne('SELECT count(*) FROM issue_copies'));
        self::assertSame(2, $this->connection()->fetchOne("SELECT count(*) FROM images WHERE imageable_type = 'publication'"));
    }

    public function testAFileThatBecomesReadableJoinsItsIssue(): void
    {
        $this->pdf('Sample.Weekly.19.December.2026.pdf', ['a', 'b'], 'santa');
        $this->file('Sample.Weekly.Week.52.2026.pdf', SamplePdf::truncated(['a', 'b']));
        $this->scanAndImport();
        self::assertCount(2, $this->issues());

        $this->pdf('Sample.Weekly.Week.52.2026.pdf', ['a', 'b'], 'santa');
        $this->scanAndImport();

        self::assertSame([['title' => 'Sample Weekly', 'issue_date' => '2026-12-19', 'week' => 52, 'year' => 2026, 'copies' => 2]], $this->issues());
    }

    public function testAFileThatGetsTheTitleOfItsOtherCopyJoinsItsIssue(): void
    {
        $this->pdf('Sample.Weekly.19.December.2026.pdf', ['a', 'b'], 'santa');
        $this->pdf('Smaple.Weekly.Week.52.2026.pdf', ['a', 'b'], 'santa');
        $this->scanAndImport();
        self::assertCount(2, $this->issues());

        new Filesystem()->rename($this->root . '/Smaple.Weekly.Week.52.2026.pdf', $this->root . '/Sample.Weekly.Week.52.2026.pdf');
        $this->scanAndImport();

        self::assertSame([['title' => 'Sample Weekly', 'issue_date' => '2026-12-19', 'week' => 52, 'year' => 2026, 'copies' => 2]], $this->issues());
    }

    public function testACorrectedIssueJoinsNoOther(): void
    {
        $this->pdf('Sample.Weekly.19.December.2026.pdf', ['a', 'b'], 'santa');
        $this->file('Sample.Weekly.Week.52.2026.pdf', SamplePdf::truncated(['a', 'b']));
        $this->scanAndImport();
        $this->connection()->executeStatement('UPDATE publication_issues SET designation_locked = true WHERE week = 52');

        $this->pdf('Sample.Weekly.Week.52.2026.pdf', ['a', 'b'], 'santa');
        $this->scanAndImport();

        self::assertCount(2, $this->issues());
    }

    public function testAFileWhoseFolderMayBeDisconnectedKeepsItsCopy(): void
    {
        $this->pdf('drive/Sample.Weekly.Week.52.2026.pdf', ['a'], 'one');
        $this->scanAndImport();

        new Filesystem()->rename($this->root . '/drive/Sample.Weekly.Week.52.2026.pdf', $this->root . '/Sample.Weekly.Week.52.2026.pdf');
        $this->scanAndImport();

        self::assertSame(
            ['Sample.Weekly.Week.52.2026.pdf', 'drive/Sample.Weekly.Week.52.2026.pdf'],
            $this->column('SELECT relative_path FROM issue_copies ORDER BY relative_path COLLATE "C"'),
        );
        self::assertCount(1, $this->issues());
    }

    public function testARescanDrawsACoverThatIsMissing(): void
    {
        $this->pdf('Sample.Weekly.Week.52.2026.pdf', ['a'], 'one');
        $this->scanAndImport();
        $this->connection()->executeStatement("DELETE FROM images WHERE imageable_type = 'publication'");

        $this->scanAndImport(rescan: true);

        self::assertSame(1, $this->connection()->fetchOne('SELECT count(cover_image_id) FROM issue_copies'));
    }

    public function testAnImportThatWasPreparedBeforeAnotherOneWroteAddsNothingTwice(): void
    {
        $this->pdf('Sample.Weekly.Week.52.2026.pdf', ['a'], 'one');
        [$message] = $this->scan();
        [$file] = $message->files;
        $read = self::getContainer()->get(IssueFileReader::class)->read($file->absolutePath);
        self::getContainer()->get(FilesDiscoveredHandler::class)($message);
        $before = $this->rows();

        $late = $this->fileInTransaction(new PreparedIssueFile($file, [], $read));

        self::assertSame(IssueFileOutcome::Filed, $late->outcome);
        self::assertFalse($late->keepsCover);
        self::assertSame($before, $this->rows());
    }

    public function testAFileWhoseCopyAnotherImportTookIsReadFirst(): void
    {
        $this->pdf('Sample.Weekly.Week.52.2026.pdf', ['a'], 'one');
        [$message] = $this->scan();
        self::getContainer()->get(FilesDiscoveredHandler::class)($message);
        [$file] = $message->files;
        $before = $this->rows();

        // The copy was found at a path that it left before this import got the library.
        $other = new DiscoveredFile($this->root . '/Other.Weekly.Week.52.2026.pdf', 'Other.Weekly.Week.52.2026.pdf', 'pdf', $file->size, $file->modifiedAt, $file->hash);
        $late = $this->fileInTransaction(new PreparedIssueFile($other, [$this->root . '/before/Sample.Weekly.Week.52.2026.pdf']));

        self::assertSame(IssueFileOutcome::Unread, $late->outcome);
        self::assertSame($before, $this->rows());
    }

    private function fileInTransaction(PreparedIssueFile $entry): FiledIssueFile
    {
        return self::getContainer()->get(TransactionPortInterface::class)->run(function () use ($entry): FiledIssueFile {
            self::getContainer()->get(PublicationRepositoryInterface::class)->lockLibrary($this->library->getId());

            return self::getContainer()->get(IssueFiling::class)->file($this->library->getId(), $entry);
        });
    }

    /** @param array<int, string> $weeks the new week of each file by its old one */
    private function renameAll(array $weeks): void
    {
        foreach ($weeks as $from => $to) {
            new Filesystem()->rename($this->root . "/Sample.Weekly.Week.{$from}.2026.pdf", $this->root . "/{$to}.moving");
        }
        foreach ($weeks as $to) {
            new Filesystem()->rename($this->root . "/{$to}.moving", $this->root . "/Sample.Weekly.Week.{$to}.2026.pdf", overwrite: true);
        }
    }

    /** @return list<string> */
    private function pathsOf(Uuid|string $issue): array
    {
        return $this->connection()->fetchFirstColumn('SELECT relative_path FROM issue_copies WHERE issue_id = :issue', ['issue' => (string) $issue]);
    }

    /** @param non-empty-list<string> $texts */
    private function pdf(string $name, array $texts, string $cover): void
    {
        $this->file($name, SamplePdf::document($texts, $cover));
    }

    private function file(string $name, string $contents): void
    {
        new Filesystem()->dumpFile($this->root . '/' . $name, $contents);
        new Filesystem()->mkdir($this->root . '/2026');
    }

    private function scanAndImport(bool $rescan = false): void
    {
        foreach ($this->scan($rescan) as $message) {
            self::getContainer()->get(FilesDiscoveredHandler::class)($message);
        }
    }

    /** @return list<FilesDiscovered> */
    private function scan(bool $rescan = false): array
    {
        $async = self::getContainer()->get('messenger.transport.async');
        self::assertInstanceOf(InMemoryTransport::class, $async);
        $async->reset();
        $tester = new CommandTester(new Application(self::$kernel)->find('app:library:scan'));
        self::assertSame(0, $tester->execute(['library' => $this->library->getSlug()->toString()] + ($rescan ? ['--rescan' => true] : [])), $tester->getDisplay());
        self::getContainer()->get(RelayOutboxHandler::class)(new RelayOutboxCommand());

        return array_filter(
            array_map(static fn (Envelope $envelope): object => $envelope->getMessage(), $async->getSent()),
            static fn (object $message): bool => $message instanceof FilesDiscovered,
        ) |> array_values(...);
    }

    /** @return list<array<string, mixed>> newest first */
    private function issues(): array
    {
        return $this->connection()->fetchAllAssociative(<<<'SQL'
            SELECT publication.title, issue.issue_date, issue.week, issue.year,
                (SELECT count(*) FROM issue_copies copy WHERE copy.issue_id = issue.id) AS copies
            FROM publication_issues issue
            JOIN publications publication ON publication.id = issue.publication_id
            ORDER BY issue.sort_date DESC NULLS LAST, issue.sort_number DESC NULLS FIRST
            SQL);
    }

    /** @return array<string, list<array<string, mixed>>> every row an import writes, with its system version */
    private function rows(): array
    {
        return array_map(
            fn (string $table): array => $this->connection()->fetchAllAssociative("SELECT xmin::text AS version, * FROM $table ORDER BY id"),
            ['publications' => 'publications', 'issues' => 'publication_issues', 'copies' => 'issue_copies'],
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
