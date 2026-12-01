<?php

declare(strict_types=1);

namespace App\Transcode\Application\DTO\DiscMenu;

/** The composed subpicture and highlight image for the buttons of one presentation. */
final readonly class DiscMenuOverlay
{
    /** @param list<DiscMenuButton> $buttons */
    public function __construct(
        public int $revision,
        public int $presentation,
        public int $button,
        public array $buttons,
    ) {
    }
}
