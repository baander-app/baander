<?php

declare(strict_types=1);

namespace App\Reading\Application\CommandHandler;

use App\Reading\Application\Command\ReportReadingPositionCommand;
use App\Reading\Application\Exception\IssueNotReadableException;
use App\Reading\Application\Exception\ReadingNotFoundException;
use App\Reading\Application\Port\IssueCopyResolverInterface;
use App\Reading\Application\Port\ReadingPositionStoreInterface;
use App\Reading\Application\Query\ReadingState;
use App\Reading\Domain\ValueObject\CopyCondition;
use App\Shared\Application\Exception\InvalidInputException;
use App\Shared\Application\Exception\NotFoundException;
use App\Shared\Application\Port\TransactionPortInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

final readonly class ReportReadingPositionHandler
{
    public function __construct(
        private ReadingPositionStoreInterface $positions,
        private IssueCopyResolverInterface $copies,
        private TransactionPortInterface $transaction,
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

        return $this->transaction->run(function () use ($command, $observedAt): ReadingState {
            if (!$this->positions->holdMember($command->member)) {
                throw new NotFoundException('The member no longer exists.');
            }
            $issue = $this->positions->holdIssue($command->issue, $command->scope);
            $copy = $this->copies->best($command->issue, $command->scope);
            if ($issue === null || $copy === null) {
                throw ReadingNotFoundException::issue($command->issue);
            }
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
