<?php

declare(strict_types=1);

namespace App\Reading\Application\CommandHandler;

use App\Reading\Application\Command\SetIssueReadCommand;
use App\Reading\Application\Exception\ReadingNotFoundException;
use App\Reading\Application\Port\IssueCopyResolverInterface;
use App\Reading\Application\Port\ReadingPositionStoreInterface;
use App\Reading\Application\Query\ReadingState;
use App\Shared\Application\Exception\NotFoundException;
use App\Shared\Application\Port\TransactionPortInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

final readonly class SetIssueReadHandler
{
    public function __construct(
        private ReadingPositionStoreInterface $positions,
        private IssueCopyResolverInterface $copies,
        private TransactionPortInterface $transaction,
        private ClockInterface $clock,
    ) {
    }

    #[AsMessageHandler]
    public function __invoke(SetIssueReadCommand $command): ReadingState
    {
        return $this->transaction->run(function () use ($command): ReadingState {
            if (!$this->positions->holdMember($command->member)) {
                throw new NotFoundException('The member no longer exists.');
            }
            $issue = $this->positions->holdIssue($command->issue, $command->scope);
            if ($issue === null || $this->copies->best($command->issue, $command->scope) === null) {
                throw ReadingNotFoundException::issue($command->issue);
            }
            $now = $this->clock->now();
            if ($command->read) {
                $this->positions->record($command->member, $issue, new ReadingState(readAt: $now), $now);
            } else {
                $this->positions->markUnread($command->member, $issue, $now);
            }

            return $this->positions->find($command->member, $issue);
        });
    }
}
