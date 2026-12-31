<?php

declare(strict_types=1);

namespace App\Tests\Integration\Reading;

use App\Activity\Application\Port\LoveKind;
use App\Activity\Infrastructure\Doctrine\LoveStore;
use App\Reading\Application\Command\MarkPublicationReadCommand;
use App\Reading\Application\Command\ReportReadingPositionCommand;
use App\Reading\Application\Command\SetPublicationLoveCommand;
use App\Reading\Application\Command\UndoPublicationReadCommand;
use App\Reading\Application\CommandHandler\MarkPublicationReadHandler;
use App\Reading\Application\CommandHandler\ReportReadingPositionHandler;
use App\Reading\Application\CommandHandler\SetPublicationLoveHandler;
use App\Reading\Application\CommandHandler\UndoPublicationReadHandler;
use App\Reading\Application\Query\PublicationRead;
use App\Reading\Infrastructure\Doctrine\ReadingPositionStore;
use App\Shared\Application\Exception\NotFoundException;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use App\Tests\Fixtures\Party\PartyCreationRace;
use App\Tests\Fixtures\Reading\ListedPublications;
use App\Tests\Fixtures\Reading\RacesReadingWrites;
use App\Tests\Fixtures\Reading\ReadableIssueCopies;
use Closure;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\NativeClock;

/**
 * A title with 500 issues is marked as read in one transaction, which locks the account, the title, its
 * issues and the positions in that order, while something else writes about one of the issues or
 * deletes the account. A love of the title locks the account and the title before it is stored.
 */
final class PublicationMarkRaceTest extends TestCase
{
    use RacesReadingWrites {
        setUp as private setUpIssues;
    }

    private const int ISSUES = 500;

    protected function setUp(): void
    {
        $this->setUpIssues();
        $this->writer->executeStatement(
            <<<'SQL'
                INSERT INTO publication_issues (id, public_id, library_id, publication_id, designation_locked, publication_locked, created_at, updated_at)
                SELECT gen_random_uuid(), lpad(CAST(number AS text), 21, '0'), library_id, id, FALSE, FALSE, now(), now()
                FROM publications, generate_series(3, CAST(:issues AS integer)) AS number
                SQL,
            ['issues' => self::ISSUES],
        );
        $this->writer->executeStatement(
            <<<'SQL'
                INSERT INTO issue_copies (id, public_id, issue_id, library_id, path, relative_path, hash, size, name_read, condition, page_count, page_sizes, has_text, fully_read, created_at, updated_at)
                SELECT gen_random_uuid(), public_id, id, library_id, '/media/' || public_id || '.pdf', public_id || '.pdf', public_id, 1000, TRUE, 'readable', 1, '[[595, 842]]', FALSE, TRUE, now(), now()
                FROM publication_issues
                SQL,
        );
        $this->writer->executeStatement(
            <<<'SQL'
                INSERT INTO library_file_index (id, library_id, path, hash, size, extension, modified_at, discovered_at, available)
                SELECT gen_random_uuid(), library_id, path, hash, 1000, 'pdf', 1798500000, now(), TRUE
                FROM issue_copies
                SQL,
        );
    }

    public function testADeletionOfTheAccountWaitsForTheMarkAndTakesItAlong(): void
    {
        $this->storePage(5);
        $deletion = null;
        $wait = null;

        $read = $this->markAll(betweenLockAndWrite: function () use (&$deletion, &$wait): void {
            $deletion = $this->start('delete', $this->member['email']);
            $wait = $this->awaitWait($deletion);
        });

        self::assertSame(self::ISSUES, $read->issues);
        self::assertNotNull($deletion);
        self::assertSame('users ' . $this->member['id']->toString(), $wait, 'It waits before it holds a position.');
        self::assertSame(['done' => true], $this->finish($deletion));
        self::assertSame(0, $this->observer->fetchOne('SELECT count(*) FROM reading_positions'));
    }

    public function testAMarkOfAnAccountThatIsGoneMarksNothing(): void
    {
        $this->observer->executeStatement('DELETE FROM users WHERE id = ?', [$this->member['id']->toString()]);

        $this->expectException(NotFoundException::class);
        try {
            $this->markAll();
        } finally {
            self::assertSame(0, $this->observer->fetchOne('SELECT count(*) FROM reading_positions'));
        }
    }

    public function testAReportThatCommitsWhileTheMarkWaitsForItIsAmongTheLostPlaces(): void
    {
        [$issue] = $this->issues;
        $this->storePage(5);
        $this->gate->beginTransaction();
        $this->gate->executeStatement(
            'UPDATE reading_positions SET page = 9, observed_at = now() WHERE issue_id = ?',
            [$issue->getId()->toString()],
        );
        $mark = $this->startWrite('mark-read', $this->member['id']->toString(), $this->publication->getState()->publicId->toString());
        self::assertStringContainsString('UPDATE reading_positions', $this->awaitWait($mark));

        $this->gate->commit();

        self::assertSame(['done' => true, 'issues' => self::ISSUES, 'places' => [$issue->getPublicId()->toString() => 9]], $this->finish($mark));
        self::assertSame(self::ISSUES, $this->countRead());
    }

    public function testAReportThatMeetsTheMarkComesAfterItAndTheIssueStaysRead(): void
    {
        [$issue] = $this->issues;
        $report = null;

        $read = $this->markAll(beforeCommit: function () use ($issue, &$report): void {
            $report = $this->startWrite('report', $this->member['id']->toString(), $issue->getPublicId()->toString(), '7');
            $this->awaitWait($report);
        });

        self::assertNotNull($report);
        self::assertSame(['done' => true], $this->finish($report));
        self::assertSame([self::ISSUES, []], [$read->issues, $read->places]);
        self::assertSame(self::ISSUES, $this->countRead());
        self::assertSame(7, $this->observer->fetchOne('SELECT page FROM reading_positions WHERE issue_id = ?', [$issue->getId()->toString()]));
        self::assertSame(self::ISSUES - 1, $this->undo($read->readAt), 'The issue that was opened since keeps its state.');
    }

    public function testAMarkThatWaitedForAJoinLeavesTheIssueOutThatIsGone(): void
    {
        [$first, $second] = $this->issues;
        $this->storePage(5);
        $this->gate->beginTransaction();
        $this->gate->executeQuery('SELECT 1 FROM reading_positions WHERE issue_id = ? FOR UPDATE', [$first->getId()->toString()])->free();
        $join = $this->startJoin($second, $first);
        self::assertStringStartsWith('reading_positions', $this->awaitWait($join));
        $mark = $this->startWrite('mark-read', $this->member['id']->toString(), $this->publication->getState()->publicId->toString());
        self::assertStringStartsWith('publication_issues', $this->awaitWait($mark));

        $this->gate->rollBack();

        self::assertSame(['done' => true], $this->finish($join));
        self::assertSame(['done' => true, 'issues' => self::ISSUES - 1, 'places' => [$second->getPublicId()->toString() => 5]], $this->finish($mark));
    }

    public function testAJoinOfTwoOfTheIssuesWaitsForTheMark(): void
    {
        [$first, $second] = $this->issues;
        $join = null;

        $this->markAll(beforeCommit: function () use ($first, $second, &$join): void {
            $join = $this->startJoin($first, $second);
            self::assertStringStartsWith('publication_issues', $this->awaitWait($join));
        });

        self::assertNotNull($join);
        self::assertSame(['done' => true], $this->finish($join));
        self::assertSame(self::ISSUES - 1, $this->countRead());
    }

    public function testTwoDevicesThatUndoOneMarkUndoItOnce(): void
    {
        $read = $this->markAll();
        $other = null;

        $undone = $this->undo($read->readAt, function () use ($read, &$other): void {
            $other = $this->startWrite(
                'undo-read',
                $this->member['id']->toString(),
                $this->publication->getState()->publicId->toString(),
                $read->readAt->format('Y-m-d\TH:i:s.uP'),
            );
            self::assertStringStartsWith('reading_positions', $this->awaitWait($other));
        });

        self::assertSame(self::ISSUES, $undone);
        self::assertNotNull($other);
        self::assertSame(['done' => true, 'count' => 0], $this->finish($other));
        self::assertSame(0, $this->countRead());
    }

    public function testADeletionOfTheAccountWaitsForAChangedLove(): void
    {
        $deletion = null;
        $wait = null;
        $write = ListedPublications::memberWrite($this->reading, PartyCreationRace::transaction($this->reading, null), function () use (&$deletion, &$wait): void {
            $deletion = $this->start('delete', $this->member['email']);
            $wait = $this->awaitWait($deletion);
        });
        $loves = new LoveStore($this->reading, new NativeClock());
        $loves->set($this->member['id'], LoveKind::Publication, $this->publication->getId());

        new SetPublicationLoveHandler($write, $loves)(new SetPublicationLoveCommand(
            $this->member['id'],
            $this->publication->getState()->publicId,
            LibraryReadScope::unrestricted(),
            loved: false,
        ));

        self::assertNotNull($deletion);
        self::assertSame('users ' . $this->member['id']->toString(), $wait);
        self::assertSame(['done' => true], $this->finish($deletion));
        self::assertSame(0, $this->observer->fetchOne('SELECT count(*) FROM publication_loves'));
    }

    /**
     * @param Closure(): void|null $betweenLockAndWrite
     * @param Closure(): void|null $beforeCommit
     */
    private function markAll(?Closure $betweenLockAndWrite = null, ?Closure $beforeCommit = null): PublicationRead
    {
        $write = ListedPublications::memberWrite($this->reading, PartyCreationRace::transaction($this->reading, $beforeCommit), $betweenLockAndWrite);

        return new MarkPublicationReadHandler($write, new ReadingPositionStore($this->reading), new NativeClock())(
            new MarkPublicationReadCommand($this->member['id'], $this->publication->getState()->publicId, LibraryReadScope::unrestricted()),
        );
    }

    /** @param Closure(): void|null $beforeCommit */
    private function undo(DateTimeImmutable $readAt, ?Closure $beforeCommit = null): int
    {
        $write = ListedPublications::memberWrite($this->reading, PartyCreationRace::transaction($this->reading, $beforeCommit));

        return new UndoPublicationReadHandler($write, new ReadingPositionStore($this->reading), new NativeClock())(
            new UndoPublicationReadCommand($this->member['id'], $this->publication->getState()->publicId, LibraryReadScope::unrestricted(), $readAt, []),
        );
    }

    /** Stores a page of the first issue, as a device reported it. */
    private function storePage(int $page): void
    {
        new ReportReadingPositionHandler(
            ReadableIssueCopies::memberWrite($this->reading, PartyCreationRace::transaction($this->reading, null)),
            new ReadingPositionStore($this->reading),
            new NativeClock(),
        )(new ReportReadingPositionCommand($this->member['id'], $this->issues[0]->getPublicId(), LibraryReadScope::unrestricted(), $page, new DateTimeImmutable()));
    }

    private function countRead(): int
    {
        return $this->observer->fetchOne('SELECT count(read_at) FROM reading_positions');
    }
}
