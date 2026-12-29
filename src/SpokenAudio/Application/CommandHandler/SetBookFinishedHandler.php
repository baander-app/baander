<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\CommandHandler;

use App\Shared\Domain\Model\Uuid;
use App\SpokenAudio\Application\Command\SetBookFinishedCommand;
use App\SpokenAudio\Application\Port\ListeningPositionStoreInterface;
use App\SpokenAudio\Application\Query\ListeningState;
use Psr\Clock\ClockInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

final readonly class SetBookFinishedHandler
{
    public function __construct(
        private ListeningChange $change,
        private ListeningPositionStoreInterface $positions,
        private ClockInterface $clock,
    ) {}

    #[AsMessageHandler]
    public function __invoke(SetBookFinishedCommand $command): ListeningState
    {
        return $this->change->of($command->member, $command->book, $command->scope, function (Uuid $book) use ($command): void {
            $now = $this->clock->now();
            if ($command->finished) {
                $this->positions->finish($command->member, $book, $now);
            } else {
                $this->positions->reset($command->member, $book, $now);
            }
        });
    }
}
