<?php

declare(strict_types=1);

namespace App\Library\Application\Port;

use App\Library\Application\Message\DiscBackupObserved;
use App\Shared\Domain\Model\Uuid;

/** The disc backups a movie library's scans observe, read from the latest complete scan. */
interface LibraryDiscBackupsInterface
{
    /**
     * The backups observed present whose title table the scan confirmed by content.
     *
     * @param list<Uuid> $backupIds
     * @return array<string, DiscBackupObserved> keyed by backup UUID
     */
    public function findConfirmed(array $backupIds): array;

    /**
     * Resolves a backup inside its library's root. A symlink counts where its target lies.
     *
     * @throws LibraryMediaFileRefusedException when the backup, its disc root or a link on them leads outside the root,
     *     a member file or directory of a folder backup leads outside the backup, or a folder backup holds more
     *     entries than a disc
     * @throws \InvalidArgumentException when the library is unknown or the backup is missing or of another kind
     */
    public function resolve(DiscBackupObserved $backup): ResolvedDiscBackup;
}
