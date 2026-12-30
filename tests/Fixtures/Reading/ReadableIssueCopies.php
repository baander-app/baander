<?php

declare(strict_types=1);

namespace App\Tests\Fixtures\Reading;

use App\Reading\Application\CommandHandler\MemberIssueWrite;
use App\Reading\Application\Port\IssueCopyResolverInterface;
use App\Reading\Application\Port\ResolvedIssueCopy;
use App\Reading\Domain\ValueObject\CopyCondition;
use App\Reading\Infrastructure\Doctrine\PageMarkStore;
use App\Reading\Infrastructure\Doctrine\ReadingPositionStore;
use App\Shared\Application\Port\TransactionPortInterface;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use Closure;
use Doctrine\ORM\EntityManagerInterface;

/** Answers a file of 60 pages for every issue. A write asks for it once it holds the member and the issue. */
final readonly class ReadableIssueCopies implements IssueCopyResolverInterface
{
    /** @param Closure(): void|null $asked runs between the locks and the write */
    private function __construct(private ?Closure $asked)
    {
    }

    /** @param Closure(): void|null $betweenLockAndWrite */
    public static function memberWrite(EntityManagerInterface $manager, TransactionPortInterface $transaction, ?Closure $betweenLockAndWrite = null): MemberIssueWrite
    {
        return new MemberIssueWrite(new ReadingPositionStore($manager), new PageMarkStore($manager), new self($betweenLockAndWrite), $transaction);
    }

    #[\Override]
    public function best(PublicId $issue, LibraryReadScope $scope): ResolvedIssueCopy
    {
        if ($this->asked !== null) {
            ($this->asked)();
        }

        return new ResolvedIssueCopy(Uuid::v7(), Uuid::v7(), '/media/sample.pdf', 'hash', 60, CopyCondition::Readable, false, 1000, 1_798_500_000);
    }
}
