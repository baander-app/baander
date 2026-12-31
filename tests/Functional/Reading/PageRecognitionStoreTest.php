<?php

declare(strict_types=1);

namespace App\Tests\Functional\Reading;

use App\Reading\Application\DTO\PageToRecognize;
use App\Reading\Application\Port\PageRecognitionStoreInterface;
use App\Reading\Domain\Model\Issue;
use App\Reading\Domain\Model\IssueCopy;
use App\Reading\Domain\ValueObject\CopyCondition;
use App\Tests\Functional\TestCase;

/** Which pages wait, in which order, and what makes them wait no more. */
final class PageRecognitionStoreTest extends TestCase
{
    use BuildsReadingLibrary;

    public function testThePagesWithoutTextOfTheNewestIssueComeFirst(): void
    {
        $publication = $this->publication($this->library(), 'Sample Weekly');
        $this->issue($publication, 'Sample.Weekly.Week.50.2026.pdf', pages: 1);
        $newest = $this->issue($publication, 'Sample.Weekly.Week.52.2026.pdf', pages: 4);
        $this->publications()->replaceText($this->copyOf($newest), ['forside', '', 'side tre', '']);
        $this->publications()->replaceText($this->copyOf($this->issue($publication, 'Sample.Weekly.Week.51.2026.pdf', pages: 1)), ['tekst']);

        self::assertSame(['waitingIssues' => 2, 'putOffIssues' => 0, 'recognizedPages' => 0], $this->store()->progress());
        self::assertSame([['Sample.Weekly.Week.52.2026.pdf', 2], ['Sample.Weekly.Week.52.2026.pdf', 4], ['Sample.Weekly.Week.50.2026.pdf', 1]], $this->keepAll('fundet'));
        self::assertSame(['waitingIssues' => 0, 'putOffIssues' => 0, 'recognizedPages' => 3], $this->store()->progress());
        self::assertSame(['forside', 'fundet', 'side tre', 'fundet'], $this->connection()->fetchFirstColumn(
            'SELECT text FROM issue_page_texts WHERE copy_id = ? ORDER BY page',
            [$this->copyOf($newest)->getId()->toString()],
        ));
    }

    public function testTheIssueAtHandIsFinishedBeforeANewerOne(): void
    {
        $publication = $this->publication($this->library(), 'Sample Weekly');
        $this->issue($publication, 'Sample.Weekly.Week.51.2026.pdf', pages: 2);
        $first = $this->nextPage();
        $this->store()->keep($first, '', []);
        $this->issue($publication, 'Sample.Weekly.Week.52.2026.pdf', pages: 1);

        $second = $this->store()->next($first->copyId);
        self::assertNotNull($second);
        self::assertSame(['Sample.Weekly.Week.51.2026.pdf', 2], [basename($second->path), $second->page]);
        $this->store()->keep($second, '', []);
        self::assertSame('Sample.Weekly.Week.52.2026.pdf', basename($this->store()->next($first->copyId)->path ?? ''));
    }

    public function testAPageWithoutWordsIsLookedAtOnce(): void
    {
        $issue = $this->issue($this->publication($this->library(), 'Sample Weekly'), 'Sample.Weekly.Week.52.2026.pdf', pages: 2);

        self::assertCount(2, $this->keepAll(''));
        self::assertSame(0, $this->connection()->fetchOne('SELECT count(*) FROM issue_page_texts'));
        self::assertFalse($this->connection()->fetchOne('SELECT has_recognized_text FROM issue_copies WHERE issue_id = ?', [$issue->getId()->toString()]));
    }

    public function testOnlyTheCopyThatMembersGetWaitsAndOnlyWhileItCanBeRead(): void
    {
        $publication = $this->publication($this->library(), 'Sample Weekly');
        $issue = $this->issue($publication, 'Sample.Weekly.Week.52.2026.pdf', pages: 1);
        $this->copy($issue, 'larger.pdf', pages: 1, size: 2000);
        $this->copy($issue, 'larger-but-gone.pdf', pages: 1, size: 9000, available: false);
        $this->copy($this->issue($publication, 'Sample.Weekly.Week.51.2026.pdf', pages: 1), 'better.pdf', pages: 1, hasText: true);
        $damaged = $this->issue($publication, 'Sample.Weekly.Week.50.2026.pdf', pages: 1);
        $this->removeFilesOf($damaged);
        $this->copy($damaged, 'damaged.pdf', condition: CopyCondition::Damaged);
        $incomplete = $this->issue($publication, 'Sample.Weekly.Week.49.2026.pdf', pages: 1);
        $this->removeFilesOf($incomplete);
        $this->copy($incomplete, 'incomplete.pdf', pages: 1, fullyRead: false);

        // The better copy says that it has text and holds none on its page, so that page waits too.
        self::assertSame([['larger.pdf', 1], ['better.pdf', 1]], $this->keepAll('fundet'));
    }

    public function testAComicNeverWaits(): void
    {
        $copy = $this->copyOf($this->issue($this->publication($this->library(), 'Sample Tales'), 'Sample Tales 012 (2019).cbz', pages: 22));

        self::assertNull($this->store()->next());
        self::assertNull($this->store()->next($copy->getId()));
        self::assertSame(['waitingIssues' => 0, 'putOffIssues' => 0, 'recognizedPages' => 0], $this->store()->progress());
    }

    public function testAFileThatAScanFoundChangedWaitsForItsImport(): void
    {
        $this->issue($this->publication($this->library(), 'Sample Weekly'), 'Sample.Weekly.Week.52.2026.pdf', pages: 1);
        $page = $this->store()->next();
        self::assertNotNull($page);
        $this->connection()->executeStatement("UPDATE library_file_index SET hash = 'other'");

        self::assertNull($this->store()->next());
        self::assertTrue($this->store()->hold($page));

        $this->connection()->executeStatement("UPDATE issue_copies SET hash = 'other'");
        self::assertFalse($this->store()->hold($page));
    }

    public function testAFileThatIsPutOffWaitsADayAndLetsTheOthersPass(): void
    {
        $publication = $this->publication($this->library(), 'Sample Weekly');
        $this->issue($publication, 'Sample.Weekly.Week.52.2026.pdf', pages: 2);
        $this->issue($publication, 'Sample.Weekly.Week.51.2026.pdf', pages: 1);
        $first = $this->nextPage();
        $this->store()->putOff($first);

        self::assertSame('Sample.Weekly.Week.51.2026.pdf', basename($this->nextPage()->path));
        self::assertSame(['waitingIssues' => 1, 'putOffIssues' => 1, 'recognizedPages' => 0], $this->store()->progress());

        $this->aDayLater();
        self::assertEquals($first, $this->nextPage());
    }

    public function testAPageThatRunsOutOfTimeIsPassedOverAfterTheLastAttempt(): void
    {
        $this->issue($this->publication($this->library(), 'Sample Weekly'), 'Sample.Weekly.Week.52.2026.pdf', pages: 3);

        foreach ([1, 1, 1, 2] as $expected) {
            $page = $this->nextPage();
            self::assertSame($expected, $page->page);
            $this->store()->putOffPage($page, 3);
            $this->aDayLater();
        }
        $this->store()->keep($this->nextPage(), '', []);
        $this->store()->putOffPage($this->nextPage(), 3);
        self::assertSame(1, $this->connection()->fetchOne('SELECT attempts FROM issue_copy_recognitions'), 'Each page has its own attempts.');
    }

    /** @return list<array{string, int}> the pages in the order in which they waited */
    private function keepAll(string $text): array
    {
        $pages = [];
        while (($page = $this->store()->next()) !== null) {
            $this->store()->keep($page, $text, $text === '' ? [] : [['text' => $text, 'box' => [1, 2, 3, 4], 'line' => 0, 'block' => 0]]);
            $pages[] = [basename($page->path), $page->page];
        }

        return $pages;
    }

    private function nextPage(): PageToRecognize
    {
        return $this->store()->next() ?? self::fail('A page waits.');
    }

    private function aDayLater(): void
    {
        $this->connection()->executeStatement("UPDATE issue_copy_recognitions SET retry_at = retry_at - interval '1 day'");
    }

    private function copyOf(Issue $issue): IssueCopy
    {
        return $this->publications()->findCopiesOfIssue($issue->getId())[0];
    }

    private function store(): PageRecognitionStoreInterface
    {
        return self::getContainer()->get(PageRecognitionStoreInterface::class);
    }
}
