<?php

declare(strict_types=1);

namespace App\Tests\Integration\Reading;

use App\Reading\Application\Command\AddHighlightCommand;
use App\Reading\Application\Command\ChangeMarkCommand;
use App\Reading\Application\Command\RemoveBookmarkCommand;
use App\Reading\Application\Command\SetBookmarkCommand;
use App\Reading\Application\CommandHandler\AddHighlightHandler;
use App\Reading\Application\CommandHandler\ChangeMarkHandler;
use App\Reading\Application\CommandHandler\RemoveBookmarkHandler;
use App\Reading\Application\CommandHandler\SetBookmarkHandler;
use App\Reading\Domain\Model\Issue;
use App\Reading\Domain\Model\IssueCopy;
use App\Reading\Domain\ValueObject\CopyCondition;
use App\Reading\Domain\ValueObject\IssueContents;
use App\Reading\Domain\ValueObject\MarkColor;
use App\Reading\Infrastructure\Doctrine\PageMarkStore;
use App\Reading\Infrastructure\Doctrine\Repository\PublicationRepository;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use App\Tests\Fixtures\Party\PartyCreationRace;
use App\Tests\Fixtures\Reading\RacesReadingWrites;
use App\Tests\Fixtures\Reading\ReadableIssueCopies;
use Closure;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\NativeClock;

/**
 * Bookmarks, highlights, joins of issues, imports that remove one, and account deletions lock the member, the issue
 * and the marks in that order, and the marks of one member in the order of issues and IDs. Each test
 * makes two of them meet between two locks of the production code, and both must complete.
 */
final class PageMarkRaceTest extends TestCase
{
    use RacesReadingWrites;

    public function testADeletionThatMeetsAChangeOfABookmark(): void
    {
        $this->store($this->issues[0], 5);
        $deletion = null;
        $wait = null;

        $this->setBookmark($this->issues[0], 5, 'Krydsord', betweenLockAndWrite: function () use (&$deletion, &$wait): void {
            $deletion = $this->start('delete', $this->member['email']);
            $wait = $this->awaitWait($deletion);
        });

        self::assertNotNull($deletion);
        self::assertSame('users ' . $this->member['id']->toString(), $wait);
        self::assertSame(['done' => true], $this->finish($deletion));
        self::assertSame([], $this->marks());
    }

    public function testADeletionThatMeetsTheRemovalOfABookmark(): void
    {
        $this->store($this->issues[0], 5);
        $deletion = null;
        $wait = null;
        $write = ReadableIssueCopies::memberWrite($this->reading, PartyCreationRace::transaction($this->reading, null), function () use (&$deletion, &$wait): void {
            $deletion = $this->start('delete', $this->member['email']);
            $wait = $this->awaitWait($deletion);
        });

        new RemoveBookmarkHandler($write, new PageMarkStore($this->reading))(
            new RemoveBookmarkCommand($this->member['id'], $this->issues[0]->getPublicId(), LibraryReadScope::unrestricted(), 5),
        );

        self::assertNotNull($deletion);
        self::assertSame('users ' . $this->member['id']->toString(), $wait);
        self::assertSame(['done' => true], $this->finish($deletion));
        self::assertSame([], $this->marks());
    }

    public function testADeletionThatMeetsAJoin(): void
    {
        [$first, $second] = $this->issues;
        $this->scanMarksInTheOrderOfTheirInsertion();
        $staying = $this->user('Ove Sprogøe');
        $held = $this->store($second, 7);
        $this->store($first, 5);
        $this->store($second, 9, $staying['id']);
        $this->hold($held);
        $deletion = $this->start('delete', $this->member['email']);
        self::assertSame("page_marks $held", $this->awaitWait($deletion));
        $join = $this->startJoin($first, $second);
        $this->awaitWait($join);

        $this->gate->rollBack();

        self::assertSame(['done' => true], $this->finish($deletion));
        self::assertSame(['done' => true], $this->finish($join));
        self::assertSame([[$staying['id']->toString(), $first->getId()->toString(), 9, null]], $this->marks());
    }

    public function testADeletionThatMeetsAJoinIntoTheLaterIssueOfTwoBookmarksOnOnePage(): void
    {
        [$first, $second] = $this->issues;
        $this->store($first, 5);
        $held = $this->store($second, 5);
        $this->hold($held);
        $join = $this->startJoin($second, $first);
        self::assertSame("page_marks $held", $this->awaitWait($join));
        $deletion = $this->start('delete', $this->member['email']);
        $this->awaitWait($deletion);

        $this->gate->rollBack();

        self::assertSame(['done' => true], $this->finish($join));
        self::assertSame(['done' => true], $this->finish($deletion));
        self::assertSame([], $this->marks());
    }

    public function testADeletionThatMeetsAnImportWhoseFileTakesThePathOfTheLastCopy(): void
    {
        [$lost, $kept] = $this->issues;
        $this->scanMarksInTheOrderOfTheirInsertion();
        $this->addCopy($lost, '/media/week 51.pdf', 'lost');
        $this->addCopy($kept, '/media/week 52.pdf', 'kept');
        $ids = [Uuid::v7()->toString(), Uuid::v7()->toString()];
        $held = $this->store($lost, 7, id: $ids[1]);
        $this->store($lost, 5, id: $ids[0]);
        $this->hold($held);
        $import = $this->startWrite('take-path', $lost->getLibraryId()->toString(), 'kept', '/media/week 52.pdf', '/media/week 51.pdf');
        self::assertSame("page_marks $held", $this->awaitWait($import));
        $deletion = $this->start('delete', $this->member['email']);
        $this->awaitWait($deletion);

        $this->gate->rollBack();

        self::assertSame(['done' => true], $this->finish($import));
        self::assertSame(['done' => true], $this->finish($deletion));
        self::assertSame([], $this->marks());
        self::assertSame([$kept->getId()->toString()], $this->observer->fetchFirstColumn('SELECT id FROM publication_issues'));
    }

    public function testADeletionThatMeetsAChangeOfAHighlight(): void
    {
        $mark = $this->store($this->issues[0], 5, color: 'yellow');
        $deletion = null;
        $wait = null;
        $write = ReadableIssueCopies::memberWrite($this->reading, PartyCreationRace::transaction($this->reading, null), function () use (&$deletion, &$wait): void {
            $deletion = $this->start('delete', $this->member['email']);
            $wait = $this->awaitWait($deletion);
        });

        $changed = new ChangeMarkHandler($write, new PageMarkStore($this->reading), new NativeClock())(
            new ChangeMarkCommand($this->member['id'], $this->publicIdOf($mark), LibraryReadScope::unrestricted(), 'Krydsord', 'pink'),
        );

        self::assertSame(['Krydsord', MarkColor::Pink], [$changed->note, $changed->passage?->color]);
        self::assertNotNull($deletion);
        self::assertSame('users ' . $this->member['id']->toString(), $wait);
        self::assertSame(['done' => true], $this->finish($deletion));
        self::assertSame([], $this->marks());
    }

    public function testADeletionThatMeetsANewHighlightLeavesTheOtherMarksAlone(): void
    {
        $other = $this->store($this->issues[0], 5, color: 'yellow');
        $deletion = null;

        $this->addHighlight($this->issues[0], function () use ($other, &$deletion): void {
            $deletion = $this->start('delete', $this->member['email']);
            $this->awaitWait($deletion);
            $this->hold($other, 'NOWAIT');
            $this->gate->rollBack();
        });

        self::assertNotNull($deletion);
        self::assertSame(['done' => true], $this->finish($deletion));
        self::assertSame([], $this->marks());
    }

    public function testAHighlightThatMeetsAnImportGoesWithTheIssueThatTheImportRemoves(): void
    {
        [$lost, $kept] = $this->issues;
        $this->addCopy($lost, '/media/week 51.pdf', 'lost');
        $this->addCopy($kept, '/media/week 52.pdf', 'kept');
        $import = null;

        $this->addHighlight($lost, function () use ($lost, &$import): void {
            $import = $this->startWrite('take-path', $lost->getLibraryId()->toString(), 'kept', '/media/week 52.pdf', '/media/week 51.pdf');
            self::assertStringStartsWith('publication_issues', $this->awaitWait($import));
        });

        self::assertNotNull($import);
        self::assertSame(['done' => true], $this->finish($import));
        self::assertSame([], $this->marks());
    }

    public function testAHighlightThatMeetsAJoinMovesWithTheIssue(): void
    {
        [$first, $second] = $this->issues;
        $this->store($first, 6, color: 'green');
        $join = null;

        $this->addHighlight($second, function () use ($first, $second, &$join): void {
            $join = $this->startJoin($first, $second);
            self::assertStringStartsWith('publication_issues', $this->awaitWait($join));
        });

        self::assertNotNull($join);
        self::assertSame(['done' => true], $this->finish($join));
        self::assertSame([$first->getId()->toString(), $first->getId()->toString()], array_column($this->marks(), 1), 'Highlights on one page stay two.');
    }

    public function testAChangeThatWaitedForAJoinFindsTheHighlightInTheOtherIssue(): void
    {
        [$first, $second] = $this->issues;
        $mark = $this->store($second, 6, color: 'yellow');
        $this->hold($mark);
        $join = $this->startJoin($first, $second);
        self::assertSame("page_marks $mark", $this->awaitWait($join));
        $change = $this->startWrite('change-mark', $this->member['id']->toString(), $this->publicIdOf($mark)->toString(), 'blue');
        self::assertStringStartsWith('publication_issues', $this->awaitWait($change));

        $this->gate->rollBack();

        self::assertSame(['done' => true], $this->finish($join));
        self::assertSame(['done' => true], $this->finish($change));
        self::assertSame(
            [[$first->getId()->toString(), 'blue']],
            $this->observer->fetchAllNumeric('SELECT issue_id, color FROM page_marks'),
        );
    }

    public function testABookmarkThatMeetsAJoinMovesWithTheIssue(): void
    {
        [$first, $second] = $this->issues;
        $join = null;

        $this->setBookmark($second, 6, 'Krydsord', betweenLockAndWrite: function () use ($first, $second, &$join): void {
            $join = $this->startJoin($first, $second);
            self::assertStringStartsWith('publication_issues', $this->awaitWait($join));
        });

        self::assertNotNull($join);
        self::assertSame(['done' => true], $this->finish($join));
        self::assertSame([[$this->member['id']->toString(), $first->getId()->toString(), 6, 'Krydsord']], $this->marks());
    }

    public function testTwoDevicesThatSetOneBookmarkAddOneAndKeepItsNote(): void
    {
        [$issue] = $this->issues;
        $other = null;

        $this->setBookmark($issue, 6, 'Krydsord', beforeCommit: function () use ($issue, &$other): void {
            $other = $this->startWrite('bookmark', $this->member['id']->toString(), $issue->getPublicId()->toString(), '6');
            $this->awaitWait($other);
        });

        self::assertNotNull($other);
        self::assertSame(['done' => true], $this->finish($other));
        self::assertSame([[$this->member['id']->toString(), $issue->getId()->toString(), 6, 'Krydsord']], $this->marks());
    }

    /**
     * @param Closure(): void|null $betweenLockAndWrite
     * @param Closure(): void|null $beforeCommit
     */
    private function setBookmark(Issue $issue, int $page, string $note, ?Closure $betweenLockAndWrite = null, ?Closure $beforeCommit = null): void
    {
        $write = ReadableIssueCopies::memberWrite($this->reading, PartyCreationRace::transaction($this->reading, $beforeCommit), $betweenLockAndWrite);

        new SetBookmarkHandler($write, new PageMarkStore($this->reading), new NativeClock())(
            new SetBookmarkCommand($this->member['id'], $issue->getPublicId(), LibraryReadScope::unrestricted(), $page, $note),
        );
    }

    /** @param Closure(): void $betweenLockAndWrite */
    private function addHighlight(Issue $issue, Closure $betweenLockAndWrite): void
    {
        $write = ReadableIssueCopies::memberWrite($this->reading, PartyCreationRace::transaction($this->reading, null), $betweenLockAndWrite);

        new AddHighlightHandler($write, new PageMarkStore($this->reading), new NativeClock())(new AddHighlightCommand(
            $this->member['id'],
            $issue->getPublicId(),
            LibraryReadScope::unrestricted(),
            page: 6,
            text: 'grøn energi',
            color: 'yellow',
            lines: [[1000, 2000, 3000, 2200]],
            note: '',
        ));
    }

    /** No plan promises a cascade the order of an index, and without the indexes it takes that of the table. */
    private function scanMarksInTheOrderOfTheirInsertion(): void
    {
        $this->observer->executeStatement('DROP INDEX uniq_page_marks_user_id_issue_id_page, idx_page_marks_user_id_issue_id, idx_page_marks_issue_id');
    }

    private function hold(string $mark, string $otherwise = ''): void
    {
        $this->gate->beginTransaction();
        $this->gate->executeQuery('SELECT 1 FROM page_marks WHERE id = ? FOR UPDATE ' . $otherwise, [$mark])->free();
    }

    private function addCopy(Issue $issue, string $path, string $hash): void
    {
        new PublicationRepository($this->reading)->addCopy(IssueCopy::create(
            issueId: $issue->getId(),
            libraryId: $issue->getLibraryId(),
            path: $path,
            relativePath: basename($path),
            hash: $hash,
            size: 1000,
            nameRead: true,
            contents: new IssueContents(CopyCondition::Readable, [[595.0, 842.5]], coverImageId: Uuid::v7(), fullyRead: true),
        ));
    }

    /** @return string the mark's ID */
    private function store(Issue $issue, int $page, ?Uuid $member = null, ?string $id = null, ?string $color = null): string
    {
        $id ??= Uuid::v7()->toString();
        $this->writer->insert('page_marks', [
            'id' => $id,
            'public_id' => new PublicId()->toString(),
            'user_id' => ($member ?? $this->member['id'])->toString(),
            'issue_id' => $issue->getId()->toString(),
            'page' => $page,
            'color' => $color,
            'text' => $color === null ? null : 'grøn energi',
            'lines' => $color === null ? null : '[[1000, 2000, 3000, 2200]]',
            'created_at' => '2026-12-01 10:00:00+00',
            'updated_at' => '2026-12-01 10:00:00+00',
        ]);

        return $id;
    }

    private function publicIdOf(string $mark): PublicId
    {
        return PublicId::fromString((string) $this->observer->fetchOne('SELECT public_id FROM page_marks WHERE id = ?', [$mark]));
    }

    /** @return list<list<mixed>> */
    private function marks(): array
    {
        return $this->observer->fetchAllNumeric('SELECT user_id, issue_id, page, note FROM page_marks');
    }
}
