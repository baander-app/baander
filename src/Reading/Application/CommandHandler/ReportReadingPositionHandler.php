<?php

declare(strict_types=1);

namespace App\Reading\Application\CommandHandler;

use App\Reading\Application\Command\ReportReadingPositionCommand;
use App\Reading\Application\Exception\IssueNotReadableException;
use App\Reading\Application\Port\ReadingPositionStoreInterface;
use App\Reading\Application\Port\ResolvedIssueCopy;
use App\Reading\Application\Query\ReadingState;
use App\Reading\Domain\ValueObject\CopyCondition;
use App\Shared\Application\Exception\InvalidInputException;
use App\Shared\Domain\Model\Uuid;
use Psr\Clock\ClockInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

final readonly class ReportReadingPositionHandler
{
    public function __construct(
        private MemberIssueWrite $write,
        private ReadingPositionStoreInterface $positions,
        private ClockInterface $clock,
    ) {
    }

    #[AsMessageHandler]
    public function __invoke(ReportReadingPositionCommand $command): ReadingState
    {
        if ($command->page < 1) {
            throw new InvalidInputException('Pages count from 1.');
        }
        // A device whose clock runs ahead would otherwise outdo every later report of the others.
        $observedAt = min($command->observedAt, $this->clock->now());

        return $this->write->of($command->member, $command->issue, $command->scope, function (Uuid $issue, ResolvedIssueCopy $copy) use ($command, $observedAt): ReadingState {
            if ($copy->condition !== CopyCondition::Readable) {
                throw new IssueNotReadableException($copy->condition);
            }
            $this->positions->record(
                $command->member,
                $issue,
                $command->page >= $copy->pageCount ? new ReadingState(readAt: $observedAt) : new ReadingState(page: $command->page),
                $observedAt,
            );

            return $this->positions->find($command->member, $issue);
        });
    }
}
