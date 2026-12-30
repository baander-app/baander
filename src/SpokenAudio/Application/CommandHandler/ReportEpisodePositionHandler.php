<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\CommandHandler;

use App\SpokenAudio\Application\Command\ReportEpisodePositionCommand;
use App\SpokenAudio\Application\Exception\PodcastNotFoundException;
use App\SpokenAudio\Application\Query\ListeningState;
use App\SpokenAudio\Domain\ValueObject\BookTimeline;
use App\SpokenAudio\Domain\ValueObject\ListenedItem;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

final readonly class ReportEpisodePositionHandler
{
    public function __construct(
        private ListeningChange $change,
        private ListeningProgress $progress,
    ) {}

    #[AsMessageHandler]
    public function __invoke(ReportEpisodePositionCommand $command): ListeningState
    {
        return $this->change->ofEpisode($command->member, $command->episode, $command->scope, function (ListenedItem $episode, BookTimeline $timeline) use ($command): void {
            if (!$this->progress->report($command->member, $episode, $timeline, $command->file->toString(), $command->offset, $command->observedAt)) {
                throw PodcastNotFoundException::episode($command->file);
            }
        });
    }
}
