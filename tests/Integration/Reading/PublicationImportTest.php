<?php

declare(strict_types=1);

namespace App\Tests\Integration\Reading;

use App\Catalog\Application\CommandHandler\FilesDiscoveredHandler;
use App\Library\Application\Message\FilesDiscovered;
use App\Library\Domain\Model\Library;
use App\Library\Domain\Repository\LibraryRepositoryInterface;
use App\Library\Domain\ValueObject\LibraryPath;
use App\Library\Domain\ValueObject\LibrarySlug;
use App\Library\Domain\ValueObject\LibraryType;
use App\Shared\Domain\Event\Outbox\RelayOutboxCommand;
use App\Shared\Domain\Event\Outbox\RelayOutboxHandler;
use App\Shared\Domain\ValueObject\FilesystemType;
use App\Tests\Fixtures\Pdf\SamplePdf;
use Doctrine\DBAL\Connection;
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
