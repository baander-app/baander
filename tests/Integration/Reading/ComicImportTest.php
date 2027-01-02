<?php

declare(strict_types=1);

namespace App\Tests\Integration\Reading;

use App\Library\Application\Port\LibraryMediaFilesInterface;
use App\Reading\Application\Port\CoverFingerprinterInterface;
use App\Reading\Application\Service\ComicInfoReader;
use App\Reading\Application\Service\IssueCoverStore;
use App\Reading\Application\Service\IssueFileReader;
use App\Reading\Application\Service\IssueFiling;
use App\Reading\Application\Service\LanguageRound;
use App\Reading\Application\Service\PublicationIngest;
use App\Reading\Domain\Repository\PublicationRepositoryInterface;
use App\Shared\Application\Port\TransactionPortInterface;
use App\Tests\Fixtures\Reading\ScansReadingFolder;
use App\Tests\Fixtures\Reading\ScriptedComics;
use App\Transcode\Application\Port\Document\DocumentCover;
use App\Transcode\Application\Port\Document\DocumentOutcome;
use App\Transcode\Application\Port\Document\DocumentPages;
use App\Transcode\Application\Port\Document\PageSize;
use App\Transcode\Application\Port\Document\PdfDocumentPortInterface;
use App\Transcode\Application\Port\Document\PdfText;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Messenger\MessageBusInterface;

/** Scans folders with comics and imports what the scan published; what the archives hold is scripted. */
final class ComicImportTest extends KernelTestCase
{
    use ScansReadingFolder;

    private const string SERIES = '<Series>Sample Tales</Series>';
    private const string MANGA = '<Manga>YesAndRightToLeft</Manga>';

    private ScriptedComics $comics;

    public function testAComicIsAnIssueWithoutWordsThatItsNameDescribes(): void
    {
        $this->comic('Sofus 05 - Den blå lygte (1936).cbz', 'lamp');

        $this->scanAndImport();

        self::assertSame([['Sofus', false, 'comic', 5, 1936, 'Den blå lygte', 1]], $this->issues());
        self::assertSame([[true, true, false, 'readable', null]], $this->connection()->fetchAllNumeric('SELECT name_read, fully_read, has_text, condition, stated FROM issue_copies'));
        self::assertSame(0, $this->connection()->fetchOne('SELECT count(*) FROM issue_page_texts'));
    }

    public function testWhatTheFileSaysOfItselfWinsAndStaysWhenTheFileGetsAnotherNameOrFolder(): void
    {
        $this->comic('smpl_tls_011.cbz', 'one', self::SERIES . '<Number>12</Number><Title>The Return</Title><Year>2019</Year>');
        $this->scanAndImport();
        $expected = [['Sample Tales', false, 'comic', 12, 2019, 'The Return', 1]];
        self::assertSame($expected, $this->issues());
        self::assertSame(1, $this->comics->reads);

        new Filesystem()->rename($this->root . '/smpl_tls_011.cbz', $this->root . '/2026/Other Tales 040 (2003).cbr');
        $this->scanAndImport();

        self::assertSame($expected, $this->issues());
        self::assertSame(1, $this->comics->reads, 'A known file is not read again.');
        self::assertSame([true], $this->column('SELECT name_read FROM issue_copies'));
    }

    public function testAComicThatIsTaggedLaterMovesToTheTitleThatTheTagNames(): void
    {
        $this->comic('Smaple Tales 012.cbz', 'one');
        $this->comic('untitled.cbz', 'two');
        $this->scanAndImport();
        $issues = $this->column('SELECT id FROM publication_issues ORDER BY number');
        self::assertSame([true, false], $this->column('SELECT name_read FROM issue_copies ORDER BY relative_path COLLATE "C"'));

        $this->comic('Smaple Tales 012.cbz', 'one', self::SERIES);
        $this->comic('untitled.cbz', 'two', self::SERIES . '<Number>13</Number>');
        $this->scanAndImport();

        self::assertSame([['Sample Tales', false, 'comic', 13, null, null, 1], ['Sample Tales', false, 'comic', 12, null, null, 1]], $this->issues());
        self::assertSame($issues, $this->column('SELECT id FROM publication_issues ORDER BY number'));
        self::assertSame([true, true], $this->column('SELECT name_read FROM issue_copies'));
    }

    public function testAnIssueWithTwoFilesMovesOnceBothNameTheOtherTitle(): void
    {
        $this->comic('Smaple Tales 012.cbz', 'one');
        $this->comic('Smaple Tales 012 (scan).cbr', 'one', salt: 'scan');
        $this->scanAndImport();
        $issue = $this->column('SELECT id FROM publication_issues');
        self::assertCount(1, $issue);

        $this->comic('Smaple Tales 012.cbz', 'one', self::SERIES . '<Title>The Return</Title>');
        $this->scanAndImport();
        self::assertSame([['Smaple Tales', false, 'comic', 12, null, 'The Return', 2]], $this->issues());

        $this->comic('Smaple Tales 012 (scan).cbr', 'one', self::SERIES, salt: 'scan');
        $this->scanAndImport();
        self::assertSame([['Sample Tales', false, 'comic', 12, null, 'The Return', 2]], $this->issues());
        self::assertSame($issue, $this->column('SELECT id FROM publication_issues'));
    }

    public function testAnIssueWithTwoFilesFollowsTheirFolderAndJoinsTheIssueThatIsThere(): void
    {
        $this->comic('Smaple Tales/012.cbz', 'one');
        $this->comic('Smaple Tales/012.cbr', 'one', salt: 'scan');
        $this->comic('Other/Sample Tales 012.cbz', 'one', salt: 'another');
        $this->scanAndImport();
        self::assertCount(2, $this->issues());

        new Filesystem()->rename($this->root . '/Smaple Tales', $this->root . '/Sample Tales');
        $this->scanAndImport();

        self::assertSame([['Sample Tales', false, 'comic', 12, null, null, 3]], $this->issues());
    }

    public function testChaptersOfSeveralVolumesAreOneTitleHoweverTheyAreTagged(): void
    {
        $chapter = static fn (int $number, int $volume, string $manga = ''): string => self::SERIES . "<Number>{$number}</Number><Volume>{$volume}</Volume>{$manga}";
        $this->comic('Sample Tales c020 (v03).cbz', 'a');
        $this->comic('Sample Tales c021 (v03).cbz', 'b', $chapter(21, 3));
        $this->comic('Sample Tales 022.cbz', 'c', $chapter(22, 4, '<Manga>Yes</Manga>'));
        $this->scanAndImport();
        self::assertSame(['Sample Tales' => false], $this->directions());

        $this->comic('Sample Tales 023.cbz', 'd', $chapter(23, 4, self::MANGA));
        $this->scanAndImport();

        self::assertSame(['Sample Tales' => true], $this->directions());
        self::assertSame([23, 22, 21, 20], array_column($this->issues(), 3));
    }

    public function testChaptersWithNumbersInAnyFormStayApart(): void
    {
        foreach (['1,5', '2,5', '#4', '#5', '-1', '1.MU', '2.MU', '½'] as $index => $number) {
            $this->comic("{$index}.cbz", 'credits', self::SERIES . "<Number>{$number}</Number>");
        }

        $this->scanAndImport();

        // Tagging programs write -1 for a number that they do not know, so that one joins the first.
        self::assertCount(7, $this->issues());
        self::assertEqualsCanonicalizing([[null, '1.5'], [null, '2.5'], [4, null], [5, null], [null, '1.MU'], [null, '2.MU'], [null, '½']], array_map(static fn (array $issue): array => [$issue[3], $issue[5]], $this->issues()));
    }

    public function testACorrectedTitleHoldsATaggedComic(): void
    {
        $this->comic('Smaple Tales 012.cbz', 'one');
        $this->scanAndImport();
        $this->connection()->executeStatement('UPDATE publication_issues SET publication_locked = true');

        $this->comic('Smaple Tales 012.cbz', 'one', self::SERIES . '<Number>13</Number>');
        $this->scanAndImport();

        self::assertSame([['Smaple Tales', false, 'comic', 13, null, null, 1]], $this->issues());
    }

    public function testChaptersWithTheSameFirstPageStayApartAndTwoFilesOfOneChapterDoNot(): void
    {
        $this->comic('Sample Tales 005 (2019).cbz', 'credits');
        $this->comic('Sample Tales 006 (2019).cbz', 'credits');
        $this->comic('Sample Tales 006.5 (2019).cbz', 'credits');
        $this->comic('Sample Tales #6 - The Return (scan).cbr', 'credits');

        $this->scanAndImport();

        self::assertSame(
            [
                ['Sample Tales', false, 'comic', null, 2019, '6.5', 1],
                ['Sample Tales', false, 'comic', 6, 2019, 'The Return', 2],
                ['Sample Tales', false, 'comic', 5, 2019, null, 1],
            ],
            $this->issues(),
        );
    }

    public function testAFileWithoutANumberJoinsTheOneThatHasIt(): void
    {
        $this->comic('Sample Tales (2012).cbz', 'one');
        $this->scanAndImport();
        $this->comic('Sample Tales 012 (2012).cbz', 'one');
        $this->scanAndImport();

        self::assertSame([['Sample Tales', false, 'comic', 12, 2012, null, 2]], $this->issues());
    }

    public function testAMagazineAndAComicStayApartWhateverTheirCovers(): void
    {
        $this->comic('Sample Tales #12.cbz', 'one');
        $this->file('Sample Tales #12.pdf', "%PDF-1.7\n");

        $this->scanAndImport(pdfCover: 'one');

        self::assertEqualsCanonicalizing([['Sample Tales', false, 'comic', 12, null, null, 1], ['Sample Tales', false, 'magazine', 12, null, null, 1]], $this->issues());
        self::assertCount(1, $this->column('SELECT id FROM publications'));
        self::assertSame(1, $this->connection()->fetchOne('SELECT count(DISTINCT cover_fingerprint) FROM issue_copies'), 'Both have the same cover.');
    }

    public function testAnyFileThatIsReadFromRightToLeftTurnsItsTitleAndNoneTurnsItBack(): void
    {
        $this->comic('Sample Tales v01.cbz', 'one');
        $this->scanAndImport();
        self::assertSame([false], $this->column('SELECT right_to_left FROM publications'));

        $this->comic('Sample Tales v02.cbz', 'two', self::MANGA);
        $this->scanAndImport();
        self::assertSame([true], $this->column('SELECT right_to_left FROM publications'));

        $this->comic('Sample Tales v03.cbz', 'three', '<Manga>No</Manga>');
        $this->comic('Sample Tales v02.cbz', 'two');
        $this->scanAndImport();
        self::assertSame([true], $this->column('SELECT right_to_left FROM publications'));
    }

    public function testATitleWhoseDirectionAnAdministratorSetKeepsIt(): void
    {
        $this->comic('Sample Tales v01.cbz', 'one');
        $this->scanAndImport();
        $this->connection()->executeStatement('UPDATE publications SET direction_locked = true');

        $this->comic('Sample Tales v02.cbz', 'two', self::MANGA);
        $this->scanAndImport();

        self::assertSame([false], $this->column('SELECT right_to_left FROM publications'));
    }

    public function testAFileThatMovesToAnotherTitleTurnsThatOneToo(): void
    {
        $this->comic('Smaple Tales v01.cbz', 'one', self::MANGA);
        $this->comic('Sample Tales v02.cbz', 'two');
        $this->scanAndImport();
        self::assertSame(['Sample Tales' => false, 'Smaple Tales' => true], $this->directions());

        new Filesystem()->rename($this->root . '/Smaple Tales v01.cbz', $this->root . '/Sample Tales v01.cbz');
        $this->scanAndImport();

        self::assertTrue($this->directions()['Sample Tales']);
    }

    public function testAFileThatStartsWithItsNumberFollowsItsFolder(): void
    {
        $this->comic('Smaple Tales/012.cbz', 'one');
        $this->comic('013.cbz', 'two');
        $this->scanAndImport();
        self::assertEqualsCanonicalizing([['Smaple Tales', false, 'comic', 12, null, null, 1], ['013', false, 'comic', null, null, null, 1]], $this->issues());
        [$issue] = $this->column('SELECT id FROM publication_issues WHERE number = 12');

        new Filesystem()->rename($this->root . '/Smaple Tales', $this->root . '/Sample Tales');
        $this->scanAndImport();

        self::assertSame(['Sample Tales'], $this->column("SELECT publication.title FROM publication_issues issue JOIN publications publication ON publication.id = issue.publication_id WHERE issue.id = '{$issue}'"));
    }

    /** @param string $salt tells files apart that hold the same */
    private function comic(string $name, string $cover, string $info = '', string $salt = ''): void
    {
        $this->file($name, ScriptedComics::file(22, $cover, $info) . str_repeat(' ', strlen($salt)));
    }

    private function scanAndImport(string $pdfCover = ''): void
    {
        $container = self::getContainer();
        $this->comics ??= new ScriptedComics();
        $documents = $this->createStub(PdfDocumentPortInterface::class);
        $documents->method('pages')->willReturn(new DocumentPages(DocumentOutcome::Done, array_fill(0, 22, new PageSize(595.0, 842.0))));
        $documents->method('cover')->willReturn(new DocumentCover(DocumentOutcome::Done, ScriptedComics::picture($pdfCover)));
        $documents->method('text')->willReturn(new PdfText(DocumentOutcome::Done, array_fill(0, 22, 'text')));
        $ingest = new PublicationIngest(
            $container->get(PublicationRepositoryInterface::class),
            new IssueFileReader($documents, $this->comics, $container->get(CoverFingerprinterInterface::class), new ComicInfoReader()),
            $container->get(IssueCoverStore::class),
            $container->get(IssueFiling::class),
            $container->get(LibraryMediaFilesInterface::class),
            $container->get(TransactionPortInterface::class),
            $container->get(MessageBusInterface::class),
            new LanguageRound($container->get(MessageBusInterface::class), new NullLogger()),
            new NullLogger(),
        );
        foreach ($this->scan() as $message) {
            self::assertSame([], $ingest->import($this->library->getId(), 'publication', $message->files)->failures);
        }
    }

    /** @return list<array{string, bool, string, ?int, ?int, ?string, int}> title, direction, kind, number, year, story and files, newest first */
    private function issues(): array
    {
        return $this->connection()->fetchAllNumeric(<<<'SQL'
            SELECT publication.title, publication.right_to_left, issue.kind, issue.number, issue.year, issue.name,
                (SELECT count(*) FROM issue_copies copy WHERE copy.issue_id = issue.id)
            FROM publication_issues issue
            JOIN publications publication ON publication.id = issue.publication_id
            ORDER BY issue.sort_date DESC NULLS LAST, issue.sort_number DESC NULLS FIRST
            SQL);
    }

    /** @return array<string, bool> by title */
    private function directions(): array
    {
        return $this->connection()->fetchAllKeyValue('SELECT title, right_to_left FROM publications ORDER BY title');
    }
}
