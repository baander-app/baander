<?php

declare(strict_types=1);

namespace App\Catalog\Infrastructure;

use App\Catalog\Application\Dto\AvailableDiscTitle;
use App\Catalog\Application\Port\DiscTitleSource;
use App\Catalog\Application\Port\DiscTitleVideoLookupInterface;
use App\Catalog\Application\Service\DiscTitleAvailability;
use App\Catalog\Domain\Repository\VideoRepositoryInterface;
use App\Library\Application\Port\LibraryDiscBackupsInterface;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use InvalidArgumentException;

final readonly class DiscTitleVideoLookup implements DiscTitleVideoLookupInterface
{
    public function __construct(
        private VideoRepositoryInterface $videos,
        private DiscTitleAvailability $discTitles,
        private LibraryDiscBackupsInterface $backups,
    ) {
    }

    public function discSourceForVideo(PublicId $videoPublicId): ?DiscTitleSource
    {
        $video = $this->videos->findByPublicId($videoPublicId);
        if ($video === null) {
            return null;
        }
        $bound = $this->discTitles->bound([$video->getId()]);
        $available = $this->discTitles->available($bound, LibraryReadScope::unrestricted());

        return $this->source($available[$video->getId()->toString()] ?? null);
    }

    public function videoForTitle(Uuid $backupId, string $titleKey): ?DiscTitleSource
    {
        return $this->source($this->discTitles->forTitle($backupId, $titleKey, LibraryReadScope::unrestricted()));
    }

    private function source(?AvailableDiscTitle $available): ?DiscTitleSource
    {
        if ($available === null) {
            return null;
        }
        try {
            $paths = $this->backups->resolve($available->backup);
        } catch (InvalidArgumentException) {
            return null;
        }
        $title = $available->bound->binding->title;

        return new DiscTitleSource(
            $available->backup->backupId,
            $available->backup->libraryId,
            $available->backup->relativePath,
            $paths->backupPath,
            $title->format,
            $title->key(),
            $title->number,
            $available->bound->videoPublicId,
            array_map(static fn (array $chapter): float => $chapter['start'], $available->title['chapters']),
        );
    }
}
