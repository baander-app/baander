<?php

declare(strict_types=1);

namespace App\Reading\Application\CommandHandler;

use App\Reading\Application\Command\AddHighlightCommand;
use App\Reading\Application\Exception\IssueNotReadableException;
use App\Reading\Application\Exception\PageOutsideIssueException;
use App\Reading\Application\Exception\TooManyMarksException;
use App\Reading\Application\Port\PageMarkStoreInterface;
use App\Reading\Application\Port\ResolvedIssueCopy;
use App\Reading\Domain\Model\PageMark;
use App\Reading\Domain\ValueObject\CopyCondition;
use App\Reading\Domain\ValueObject\Passage;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\Service\MarkText;
use App\Shared\Domain\ValueObject\MarkColor;
use Psr\Clock\ClockInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

final readonly class AddHighlightHandler
{
    public function __construct(
        private MemberIssueWrite $write,
        private PageMarkStoreInterface $marks,
        private ClockInterface $clock,
    ) {
    }

    #[AsMessageHandler]
    public function __invoke(AddHighlightCommand $command): PageMark
    {
        $passage = new Passage((string) MarkText::plain($command->text), MarkColor::from($command->color), $command->lines);

        return $this->write->of($command->member, $command->issue, $command->scope, function (Uuid $issue, ResolvedIssueCopy $copy) use ($command, $passage): PageMark {
            if ($copy->condition !== CopyCondition::Readable) {
                throw new IssueNotReadableException($copy->condition);
            }
            if ($command->page < 1 || $command->page > $copy->pageCount) {
                throw new PageOutsideIssueException($command->page);
            }
            if ($this->marks->count($command->member, $issue) >= MarkText::MAX_MARKS) {
                throw new TooManyMarksException();
            }

            return $this->marks->addHighlight($command->member, $issue, $command->page, $passage, $command->note, $this->clock->now());
        });
    }
}
