<?php

declare(strict_types=1);

namespace App\Transcode\Application\DTO\DiscMenu;

/**
 * The composed subpicture and highlight image for the buttons of one presentation, at its image
 * size. With an action image the revision also has the selected button drawn in its activated
 * colours. Presentation 0 is a plane without a presentation behind it: a Blu-ray pop-up menu
 * over the playing title, or a BD-J menu drawn without a playlist.
 */
final readonly class DiscMenuOverlay
{
    /** @param list<DiscMenuButton> $buttons */
    public function __construct(
        public int $revision,
        public int $presentation,
        public int $button,
        public array $buttons,
        public bool $action = false,
        public int $width = 0,
        public int $height = 0,
        public bool $popup = false,
    ) {
    }
}
