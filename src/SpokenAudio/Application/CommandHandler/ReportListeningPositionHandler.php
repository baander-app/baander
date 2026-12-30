<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\CommandHandler;

use App\SpokenAudio\Application\Command\ReportListeningPositionCommand;
use App\SpokenAudio\Application\Exception\AudiobookNotFoundException;
use App\SpokenAudio\Application\Query\ListeningState;
use App\SpokenAudio\Domain\ValueObject\BookTimeline;
use App\SpokenAudio\Domain\ValueObject\ListenedItem;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

final readonly class ReportListeningPositionHandler
{
    public function __construct(
        private ListeningChange $change,
        private ListeningProgress $progress,
    ) {}

    #[AsMessageHandler]
    public function __invoke(ReportListeningPositionCommand $command): ListeningState
    {
        return $this->change->ofBook($command->member, $command->book, $command->scope, function (ListenedItem $book, BookTimeline $timeline) use ($command): void {
            if (!$this->progress->report($command->member, $book, $timeline, $command->file->toString(), $command->offset, $command->observedAt)) {
                throw AudiobookNotFoundException::file($command->file);
            }
        });
    }
}
