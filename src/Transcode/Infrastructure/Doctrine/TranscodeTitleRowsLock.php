<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\Doctrine;

use App\Shared\Application\Port\DeletedTitles;
use App\Shared\Application\Port\TitleRowsLockInterface;
use App\Shared\Domain\Model\Uuid;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;

/**
 * Locks the Transcode rows of videos. A start locks the video before any of them, in a mode for which its deletion
 * waits, so the deletion, which holds the video, meets only a media worker and a playback control here.
 */
final readonly class TranscodeTitleRowsLock implements TitleRowsLockInterface
{
    public function __construct(private Connection $connection)
    {
    }

    #[\Override]
    public function lockRows(DeletedTitles $titles): void
    {
        if ($titles->videos !== []) {
            new TranscodeDeletionLock($this->connection)->lock(
                'job.video_id IN (:videos)',
                'session.video_id IN (:videos)',
                'menu.video_id IN (:videos)',
                ['videos' => array_map(static fn (Uuid $video): string => $video->toString(), $titles->videos)],
                ['videos' => ArrayParameterType::STRING],
            );
        }
    }
}
