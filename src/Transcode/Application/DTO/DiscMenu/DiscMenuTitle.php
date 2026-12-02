<?php

declare(strict_types=1);

namespace App\Transcode\Application\DTO\DiscMenu;

use App\Shared\Domain\Model\PublicId;

/**
 * A title the authored navigation started, as the Video and position that play it. The number
 * is the disc's own title number, which the player names when it returns to the menu or reports
 * the end of the title. The stream numbers are the disc's logical audio and subpicture streams
 * active at the start; a null subtitle stream means subtitles are off. The sequence counts the
 * titles the session started, so a player tells a new start of the same title from the last one.
 */
final readonly class DiscMenuTitle
{
    public function __construct(
        public PublicId $videoPublicId,
        public int $chapter,
        public float $startSeconds,
        public ?string $audioLanguage,
        public ?string $subtitleLanguage,
        public int $number = 1,
        public int $sequence = 1,
        public ?int $audioStream = null,
        public ?int $subtitleStream = null,
    ) {
    }
}
