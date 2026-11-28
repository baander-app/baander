<?php

declare(strict_types=1);

namespace App\Catalog\Application\Command\Intro;

final readonly class SetEpisodeIntroCommand
{
    public function __construct(
        public string $library,
        public string $seasonId,
        public string $placementEpisodeId,
        public bool $noIntro,
        public ?float $startSeconds = null,
        public ?float $endSeconds = null,
    ) {
    }
}
