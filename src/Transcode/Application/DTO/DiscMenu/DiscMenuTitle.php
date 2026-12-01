<?php

declare(strict_types=1);

namespace App\Transcode\Application\DTO\DiscMenu;

use App\Shared\Domain\Model\PublicId;

/** A title the authored navigation started, as the Video and chapter start that play it. */
final readonly class DiscMenuTitle
{
    public function __construct(
        public PublicId $videoPublicId,
        public int $chapter,
        public float $startSeconds,
        public ?string $audioLanguage,
        public ?string $subtitleLanguage,
    ) {
    }
}
