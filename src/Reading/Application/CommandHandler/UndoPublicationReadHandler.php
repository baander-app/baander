<?php

declare(strict_types=1);

namespace App\Reading\Application\CommandHandler;

use App\Reading\Application\Command\UndoPublicationReadCommand;
use App\Reading\Application\Port\ReadingPositionStoreInterface;
use App\Shared\Domain\Model\Uuid;
use Psr\Clock\ClockInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

final readonly class UndoPublicationReadHandler
{
    public function __construct(
        private MemberPublicationWrite $write,
        private ReadingPositionStoreInterface $positions,
        private ClockInterface $clock,
    ) {
    }

    /** @return int how many issues are unread again */
    #[AsMessageHandler]
    public function __invoke(UndoPublicationReadCommand $command): int
    {
        return $this->write->of(
            $command->member,
            $command->publication,
            $command->scope,
            fn (Uuid $publication): int => $this->positions->undoAllRead($command->member, $publication, $command->readAt, $command->places, $this->clock->now()),
        );
    }
}
