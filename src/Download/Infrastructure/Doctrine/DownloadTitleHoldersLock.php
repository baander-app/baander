<?php

declare(strict_types=1);

namespace App\Download\Infrastructure\Doctrine;

use App\Shared\Application\Port\DeletedTitles;
use App\Shared\Application\Port\TitleHoldersLockInterface;
use App\Shared\Domain\Model\Uuid;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use LogicException;

/**
 * Locks the downloads of the videos and then their estimates, each in ID order, as an account departure locks
 * those of its member. A worker holds a download, and a member's request all their estimates, and then takes
 * the video through a foreign key.
 *
 * SQL, so that no download is loaded. FOR UPDATE is the mode of the cascade's DELETE.
 */
final readonly class DownloadTitleHoldersLock implements TitleHoldersLockInterface
{
    public function __construct(private Connection $connection)
    {
    }

    #[\Override]
    public function lockHolders(DeletedTitles $titles): void
    {
        if (!$this->connection->isTransactionActive()) {
            throw new LogicException('Lock the downloads of a video inside the transaction that deletes it.');
        }
        if ($titles->videos === []) {
            return;
        }

        $videos = ['videos' => array_map(static fn (Uuid $video): string => $video->toString(), $titles->videos)];
        foreach ([
            'SELECT id FROM offline_downloads WHERE video_id IN (:videos) ORDER BY id FOR UPDATE',
            'SELECT id FROM download_estimates WHERE video_id IN (:videos) ORDER BY id FOR UPDATE',
        ] as $locking) {
            $this->connection->executeQuery($locking, $videos, ['videos' => ArrayParameterType::STRING])->free();
        }
    }
}
