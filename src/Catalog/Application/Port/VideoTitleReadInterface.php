<?php

declare(strict_types=1);

namespace App\Catalog\Application\Port;

use App\Catalog\Application\Dto\VideoTitle;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;

/**
 * Names a video by the title it plays as, chosen as a member's player titles it: a movie before an
 * episode, then the title its placement lists first. A video that is only an extra is titled as one;
 * retired episodes title nothing.
 */
interface VideoTitleReadInterface
{
    /**
     * What the video plays as in the scope's libraries, with what a file of it is named and tagged
     * by; null when no title there plays it.
     */
    public function titleOf(Uuid $videoId, LibraryReadScope $scope): ?VideoTitle;

    /**
     * @param list<Uuid> $videoIds
     * @return array<string, VideoTitle> by video ID; a video no title plays is left out
     */
    public function titlesOf(array $videoIds, LibraryReadScope $scope): array;

    /**
     * The videos' public IDs, whoever may see them.
     *
     * @param list<Uuid> $videoIds
     * @return array<string, PublicId> by video ID; a deleted video is left out
     */
    public function publicIdsOf(array $videoIds): array;
}
