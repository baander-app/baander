<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Reading\Application\Command\ReportReadingPositionCommand;
use App\Reading\Application\CommandHandler\ReportReadingPositionHandler;
use App\Reading\Application\Port\IssueCopyResolverInterface;
use App\Reading\Application\Port\ResolvedIssueCopy;
use App\Reading\Application\Query\ReadingState;
use App\Reading\Domain\Model\Issue;
use App\Reading\Domain\Model\Publication;
use App\Reading\Domain\ValueObject\CopyCondition;
use App\Reading\Domain\ValueObject\IssueDesignation;
use App\Reading\Infrastructure\Doctrine\ReadingPositionStore;
use App\Reading\Infrastructure\Doctrine\Repository\PublicationRepository;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use App\Tests\Fixtures\Catalog\ArtistImportIdentityRace;
use App\Tests\Fixtures\Party\PartyCreationRace;
use App\Tests\Fixtures\Party\PartyRaceChild;
use App\Tests\Fixtures\Party\RacesAccountDeletion;
use App\Tests\Support\FixtureTables;
use DateTimeImmutable;
use Doctrine\ORM\EntityManager;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\NativeClock;

/**
 * Position reports, joins of issues and account deletions lock the member, the issue and the
 * position in that order, and the positions of one member in the order of their issues. Each test
 * makes two of them meet between two locks of the production code, and both must complete.
 */
final class AccountDeletionReadingLockTest extends TestCase
{
    use RacesAccountDeletion {
        setUp as private setUpRace;
    }

    private EntityManager $reading;

    /** @var array{id: Uuid, publicId: string, email: string} */
    private array $member;

    /** @var array{Issue, Issue} in the order of their IDs */
    private array $issues;

    protected function setUp(): void
    {
        $this->setUpRace();
        FixtureTables::copy($this->observer, ['publications', 'publication_issues', 'issue_copies', 'reading_positions']);
        $this->observer->executeStatement(
            'ALTER TABLE reading_positions ADD CONSTRAINT fk_reading_positions_user_id FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE',
        );
        $this->reading = ArtistImportIdentityRace::entityManager($this->writer);
        $this->member = $this->user('Member');
        $publications = new PublicationRepository($this->reading);
        $publication = Publication::create(Uuid::v7(), 'sample weekly', 'Sample Weekly');
        $publications->add($publication);
        $this->issues = [Issue::create($publication, new IssueDesignation()), Issue::create($publication, new IssueDesignation())];
        self::assertLessThan($this->issues[1]->getId()->toString(), $this->issues[0]->getId()->toString());
        array_walk($this->issues, $publications->addIssue(...));
    }

    public function testADeletionThatMeetsAPositionReport(): void
    {
        $this->store($this->issues[0], 5);
        $deletion = null;
        $wait = null;

        $stored = $this->report($this->issues[0], 6, function () use (&$deletion, &$wait): void {
            $deletion = $this->start('delete', $this->member['email']);
            $wait = $this->awaitWait($deletion);
        });

        self::assertSame(6, $stored->page);
        self::assertNotNull($deletion);
        self::assertSame('users ' . $this->member['id']->toString(), $wait, 'It waits before it holds a position.');
        self::assertSame(['done' => true], $this->finish($deletion));
        self::assertSame([], $this->positions());
    }

    public function testADeletionThatMeetsAJoin(): void
    {
        [$first, $second] = $this->issues;
        // A cascade that scans the table reaches the later issue first; no plan promises it another order.
        $this->observer->executeStatement('ALTER TABLE reading_positions DROP CONSTRAINT reading_positions_pkey');
        $staying = $this->user('Staying member');
        $this->store($second, 7);
        $this->store($first, 5);
        $this->store($second, 9, $staying['id']);
        $this->gate->beginTransaction();
        $this->gate->executeQuery(
            'SELECT 1 FROM reading_positions WHERE user_id = ? AND issue_id = ? FOR UPDATE',
            [$this->member['id']->toString(), $second->getId()->toString()],
        )->free();
        $deletion = $this->start('delete', $this->member['email']);
        self::assertStringStartsWith('reading_positions', $this->awaitWait($deletion));
        $join = $this->startJoin($first, $second);
        $this->awaitWait($join);

        $this->gate->rollBack();

        self::assertSame(['done' => true], $this->finish($deletion));
        self::assertSame(['done' => true], $this->finish($join));
        self::assertSame([[$staying['id']->toString(), $first->getId()->toString(), 9]], $this->positions());
    }

    public function testAPositionReportThatMeetsAJoinMovesWithTheIssue(): void
    {
        [$first, $second] = $this->issues;
        $this->store($second, 5);
        $join = null;

        $this->report($second, 6, function () use ($first, $second, &$join): void {
            $join = $this->startJoin($first, $second);
            self::assertStringStartsWith('publication_issues', $this->awaitWait($join));
        });

        self::assertNotNull($join);
        self::assertSame(['done' => true], $this->finish($join));
        self::assertSame([[$this->member['id']->toString(), $first->getId()->toString(), 6]], $this->positions());
    }

    /** @param \Closure(): void $betweenLockAndWrite */
    private function report(Issue $issue, int $page, \Closure $betweenLockAndWrite): ReadingState
    {
        $copies = $this->createStub(IssueCopyResolverInterface::class);
        $copies->method('best')->willReturnCallback(static function () use ($issue, $betweenLockAndWrite): ResolvedIssueCopy {
            $betweenLockAndWrite();

            return new ResolvedIssueCopy(Uuid::v7(), $issue->getLibraryId(), '/media/sample.pdf', 'hash', 60, CopyCondition::Readable, false, 1000, 1_798_500_000);
        });

        return new ReportReadingPositionHandler(
            new ReadingPositionStore($this->reading),
            $copies,
            PartyCreationRace::transaction($this->reading, null),
            new NativeClock(),
        )(new ReportReadingPositionCommand($this->member['id'], $issue->getPublicId(), LibraryReadScope::unrestricted(), $page, new DateTimeImmutable()));
    }

    /** @return array{process: resource, output: resource, application: string} */
    private function startJoin(Issue $issue, Issue $joined): array
    {
        $child = PartyRaceChild::start(
            '../Reading/reading-join.php',
            'reading_join_',
            $this->schema,
            $issue->getPublicId()->toString(),
            $joined->getPublicId()->toString(),
        );
        $this->children[] = $child;

        return $child;
    }

    private function store(Issue $issue, int $page, ?Uuid $member = null): void
    {
        $this->writer->insert('reading_positions', [
            'user_id' => ($member ?? $this->member['id'])->toString(),
            'issue_id' => $issue->getId()->toString(),
            'page' => $page,
            'observed_at' => '2026-12-01 10:00:00+00',
        ]);
    }

    /** @return list<list<mixed>> */
    private function positions(): array
    {
        return $this->observer->fetchAllNumeric('SELECT user_id, issue_id, page FROM reading_positions');
    }
}
