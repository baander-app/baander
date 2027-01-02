<?php

declare(strict_types=1);

namespace App\Tests\Fixtures\Reading;

use App\Reading\Application\CommandHandler\MemberPublicationWrite;
use App\Reading\Application\Port\ReadingCatalogReadInterface;
use App\Reading\Application\Query\IssueDetail;
use App\Reading\Application\Query\IssueOrder;
use App\Reading\Application\Query\PublicationOrder;
use App\Reading\Application\Query\PublicationSummary;
use App\Reading\Infrastructure\Doctrine\ReadingPositionStore;
use App\Shared\Application\Port\TransactionPortInterface;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\SearchOptions;
use App\Shared\Domain\Model\SearchResult;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use Closure;
use Doctrine\ORM\EntityManagerInterface;
use LogicException;

/** Lists every title. A write asks for it once it holds the member and the title. */
final readonly class ListedPublications implements ReadingCatalogReadInterface
{
    /** @param Closure(): void|null $asked runs between the locks and the write */
    private function __construct(private ?Closure $asked)
    {
    }

    /** @param Closure(): void|null $betweenLockAndWrite */
    public static function memberWrite(EntityManagerInterface $manager, TransactionPortInterface $transaction, ?Closure $betweenLockAndWrite = null): MemberPublicationWrite
    {
        return new MemberPublicationWrite(new ReadingPositionStore($manager), new self($betweenLockAndWrite), $transaction);
    }

    #[\Override]
    public function publication(PublicId $id, LibraryReadScope $scope, ?Uuid $member, bool $administered = false): PublicationSummary
    {
        if ($this->asked !== null) {
            ($this->asked)();
        }

        return new PublicationSummary($id->toString(), 'Sample Weekly', false, null, $id->toString(), 1, 1, 0, false, null);
    }

    #[\Override]
    public function publications(SearchOptions $options, LibraryReadScope $scope, ?Uuid $member, ?PublicId $library = null, PublicationOrder $order = PublicationOrder::Title): never
    {
        throw self::notAsked();
    }

    #[\Override]
    public function issues(PublicId $publication, SearchOptions $options, LibraryReadScope $scope, ?Uuid $member, IssueOrder $order = IssueOrder::Newest, bool $unreadOnly = false): never
    {
        throw self::notAsked();
    }

    #[\Override]
    public function issuesNamed(SearchOptions $options, LibraryReadScope $scope, ?Uuid $member): never
    {
        throw self::notAsked();
    }

    #[\Override]
    public function summaries(array $issues, LibraryReadScope $scope, ?Uuid $member): never
    {
        throw self::notAsked();
    }

    #[\Override]
    public function issue(PublicId $id, LibraryReadScope $scope, ?Uuid $member, bool $administered = false): ?IssueDetail
    {
        throw self::notAsked();
    }

    #[\Override]
    public function continueReading(Uuid $member, SearchOptions $options, LibraryReadScope $scope): SearchResult
    {
        throw self::notAsked();
    }

    #[\Override]
    public function reviews(SearchOptions $options, ?Uuid $member): SearchResult
    {
        throw self::notAsked();
    }

    private static function notAsked(): LogicException
    {
        return new LogicException('A write about a title reads no list.');
    }
}
