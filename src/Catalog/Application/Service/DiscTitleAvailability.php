<?php

declare(strict_types=1);

namespace App\Catalog\Application\Service;

use App\Catalog\Application\Dto\AvailableDiscTitle;
use App\Catalog\Domain\ReadModel\BoundDiscTitle;
use App\Catalog\Domain\Repository\DiscTitleBindingRepositoryInterface;
use App\Catalog\Domain\ValueObject\DiscSourceRevision;
use App\Library\Application\Message\DiscBackupObserved;
use App\Library\Application\Port\LibraryDiscBackupsInterface;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;

/**
 * Decides which bound disc titles can play, from the bindings and the Library's current
 * observations: the backup is present in a library of the scope, its confirmed title table still
 * lists the title, and the Video's probe is usable and was taken from that table's revision.
 *
 * @phpstan-import-type DiscTitleMetadata from DiscBackupObserved
 */
final readonly class DiscTitleAvailability
{
    public function __construct(
        private DiscTitleBindingRepositoryInterface $bindings,
        private LibraryDiscBackupsInterface $backups,
    ) {
    }

    /**
     * @param list<Uuid> $videoIds
     * @return array<string, BoundDiscTitle> the given Videos that are disc titles, available or not, keyed by video UUID
     */
    public function bound(array $videoIds): array
    {
        return $this->bindings->findBoundByVideoIds($videoIds);
    }

    /**
     * @param array<string, BoundDiscTitle> $bound
     * @return array<string, AvailableDiscTitle> keyed by video UUID
     */
    public function available(array $bound, LibraryReadScope $scope): array
    {
        $backupIds = [];
        foreach ($bound as $title) {
            $backupIds[$title->binding->discBackupId->toString()] = $title->binding->discBackupId;
        }
        $backups = $this->backups->findConfirmed(array_values($backupIds));
        $available = [];
        foreach ($bound as $videoId => $title) {
            $backup = $backups[$title->binding->discBackupId->toString()] ?? null;
            $entry = $backup === null ? null : self::availableTitle($title, $backup, $scope);
            if ($entry !== null) {
                $available[$videoId] = $entry;
            }
        }

        return $available;
    }

    public function forTitle(Uuid $backupId, string $titleKey, LibraryReadScope $scope): ?AvailableDiscTitle
    {
        $title = $this->bindings->findBoundByTitle($backupId, $titleKey);
        $backup = $title === null ? null : ($this->backups->findConfirmed([$backupId])[$backupId->toString()] ?? null);

        return $title === null || $backup === null ? null : self::availableTitle($title, $backup, $scope);
    }

    private static function availableTitle(BoundDiscTitle $bound, DiscBackupObserved $backup, LibraryReadScope $scope): ?AvailableDiscTitle
    {
        $metadata = $backup->metadata;
        if ($metadata === null || !$scope->allows($backup->libraryId) || !isset($bound->probe['videoStreamIndex'])
            || $bound->binding->sourceRevision !== DiscSourceRevision::of($metadata)) {
            return null;
        }
        foreach ($metadata['titles'] as $title) {
            if ($title['key'] === $bound->binding->title->key()) {
                return new AvailableDiscTitle($bound, $backup, $title);
            }
        }

        return null;
    }
}
