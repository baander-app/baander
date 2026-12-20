<?php

declare(strict_types=1);

namespace App\Catalog\Application\Port;

use App\Catalog\Application\Dto\VideoTitle;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;

/**
 * Names a video by the title it plays as, chosen as a member's player titles it: a movie before an
 * episode, then the title its placement lists first. Extras and retired episodes title nothing.
 */
interface VideoTitleReadInterface
{
    /**
     * The movie or episode the video plays as in the scope's libraries, with what a file of it is
     * named and tagged by; null when no movie or episode there plays it.
     */
    public function titleOf(Uuid $videoId, LibraryReadScope $scope): ?VideoTitle;
}
