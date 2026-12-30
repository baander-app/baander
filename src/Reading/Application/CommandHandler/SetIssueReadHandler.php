<?php

declare(strict_types=1);

namespace App\Reading\Application\CommandHandler;

use App\Reading\Application\Command\SetIssueReadCommand;
use App\Reading\Application\Port\ReadingPositionStoreInterface;
use App\Reading\Application\Query\ReadingState;
use App\Shared\Domain\Model\Uuid;
use Psr\Clock\ClockInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

final readonly class SetIssueReadHandler
{
    public function __construct(
        private MemberIssueWrite $write,
        private ReadingPositionStoreInterface $positions,
        private ClockInterface $clock,
    ) {
    }

    #[AsMessageHandler]
    public function __invoke(SetIssueReadCommand $command): ReadingState
    {
        return $this->write->of($command->member, $command->issue, $command->scope, function (Uuid $issue) use ($command): ReadingState {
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
