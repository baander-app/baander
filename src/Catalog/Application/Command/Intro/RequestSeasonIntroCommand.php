<?php

declare(strict_types=1);

namespace App\Catalog\Application\Command\Intro;

final readonly class RequestSeasonIntroCommand
{
    public function __construct(
        public string $library,
        public string $seasonId,
        public bool $inline = false,
    ) {
    }
}
