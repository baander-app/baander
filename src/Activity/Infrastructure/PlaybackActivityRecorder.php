<?php

declare(strict_types=1);

namespace App\Activity\Infrastructure;

use App\Activity\Application\Command\RecordPlayCommand;
use App\Activity\Application\CommandHandler\RecordPlayHandler;
use App\Activity\Application\Port\PlaybackActivityRecorderInterface;
use App\Shared\Domain\Model\Uuid;

final readonly class PlaybackActivityRecorder implements PlaybackActivityRecorderInterface
{
    public function __construct(private RecordPlayHandler $handler)
    {
    }

    public function recordSongPlay(Uuid $userId, Uuid $songId, ?string $platform = null, ?string $player = null): void
    {
        ($this->handler)(new RecordPlayCommand(
            userId: $userId,
            songId: $songId,
            platform: $platform,
            player: $player,
        ));
    }
}
