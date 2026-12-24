<?php

declare(strict_types=1);

namespace App\Activity\Infrastructure;

use App\Activity\Application\Command\RecordPlayCommand;
use App\Activity\Application\CommandHandler\RecordPlayHandler;
use App\Activity\Application\Port\PlaybackActivityRecorderInterface;
use App\Shared\Domain\Model\Uuid;
use DateTimeImmutable;

final readonly class PlaybackActivityRecorder implements PlaybackActivityRecorderInterface
{
    public function __construct(private RecordPlayHandler $handler)
    {
    }

    public function recordSongPlay(
        Uuid $userId,
        Uuid $songId,
        Uuid $albumId,
        ?string $player = null,
        ?DateTimeImmutable $playedAt = null,
    ): void {
        ($this->handler)(new RecordPlayCommand(
            userId: $userId,
            songId: $songId,
            albumId: $albumId,
            player: $player,
            playedAt: $playedAt,
        ));
    }
}
