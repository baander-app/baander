<?php

declare(strict_types=1);

namespace App\Reading\Application\CommandHandler;

use App\Reading\Application\Command\SetBookmarkCommand;
use App\Reading\Application\Exception\IssueNotReadableException;
use App\Reading\Application\Exception\PageOutsideIssueException;
use App\Reading\Application\Exception\TooManyMarksException;
use App\Reading\Application\Port\PageMarkStoreInterface;
use App\Reading\Application\Port\ResolvedIssueCopy;
use App\Reading\Domain\Model\PageMark;
use App\Reading\Domain\ValueObject\CopyCondition;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\Service\MarkText;
use Psr\Clock\ClockInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

final readonly class SetBookmarkHandler
{
    public function __construct(
        private MemberIssueWrite $write,
        private PageMarkStoreInterface $marks,
        private ClockInterface $clock,
    ) {
    }

    #[AsMessageHandler]
    public function __invoke(SetBookmarkCommand $command): PageMark
    {
        return $this->write->of($command->member, $command->issue, $command->scope, function (Uuid $issue, ResolvedIssueCopy $copy) use ($command): PageMark {
            if ($copy->condition !== CopyCondition::Readable) {
                throw new IssueNotReadableException($copy->condition);
            }
            // One that a shorter file left past the end can still get another note.
            if (!$this->marks->hasBookmark($command->member, $issue, $command->page)) {
                if ($command->page < 1 || $command->page > $copy->pageCount) {
                    throw new PageOutsideIssueException($command->page);
                }
                // The devices of one member share the lock on the account, so together they can pass the limit by a few.
                if ($this->marks->count($command->member, $issue) >= MarkText::MAX_MARKS) {
                    throw new TooManyMarksException();
                }
            }

            return $this->marks->setBookmark($command->member, $issue, $command->page, $command->note, $this->clock->now());
        });
    }
}
