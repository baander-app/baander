<?php

declare(strict_types=1);

namespace App\Media\Infrastructure\Service;

use App\Library\Application\Port\LibraryMediaFileResolverInterface;
use App\Media\Application\DTO\SpokenSource;
use App\Media\Application\Port\MediaReadScopeProviderInterface;
use App\Media\Application\Port\PlaybackMediaUnavailable;
use App\Media\Application\Port\SpokenItemsInterface;
use App\Media\Application\Port\SpokenSourcePortInterface;
use App\Shared\Application\Exception\ConflictException;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\MediaContainer;
use App\Shared\Domain\ValueObject\MediaKind;
use InvalidArgumentException;

final readonly class SpokenSourceService implements SpokenSourcePortInterface
{
    public function __construct(
        private SpokenItemsInterface $items,
        private MediaReadScopeProviderInterface $scopes,
        private LibraryMediaFileResolverInterface $mediaFiles,
    ) {}

    public function source(Uuid $owner, PublicId $file): SpokenSource
    {
        $found = $this->items->file($file);
        if ($found === null || !$this->scopes->forUser($owner)->getLibraries()->allows($found->libraryId)) {
            throw new PlaybackMediaUnavailable();
        }
        try {
            $path = $this->mediaFiles->resolve($found->libraryId, $found->path);
        } catch (InvalidArgumentException $refusal) {
            throw new ConflictException('Playback media is unavailable.', ['reason' => 'media_unavailable'], $refusal);
        }

        return new SpokenSource(
            $found,
            $path,
            MediaContainer::identify(MediaKind::Audio, $found->containerFormat, pathinfo($found->path, PATHINFO_EXTENSION)),
        );
    }
}
