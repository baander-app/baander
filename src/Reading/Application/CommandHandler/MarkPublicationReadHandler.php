<?php

declare(strict_types=1);

namespace App\Reading\Application\CommandHandler;

use App\Reading\Application\Command\MarkPublicationReadCommand;
use App\Reading\Application\Port\ReadingPositionStoreInterface;
use App\Reading\Application\Query\PublicationRead;
use App\Shared\Domain\Model\Uuid;
use Psr\Clock\ClockInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

final readonly class MarkPublicationReadHandler
{
    public function __construct(
        private MemberPublicationWrite $write,
        private ReadingPositionStoreInterface $positions,
        private ClockInterface $clock,
    ) {
    }

    #[AsMessageHandler]
    public function __invoke(MarkPublicationReadCommand $command): PublicationRead
    {
        return $this->write->of(
            $command->member,
            $command->publication,
            $command->scope,
            fn (Uuid $publication): PublicationRead => $this->positions->markAllRead($command->member, $publication, $this->clock->now()),
        );
    }
}
