<?php

declare(strict_types=1);

namespace App\Catalog\Application\Query\Intro;

final readonly class InspectSeasonIntroQuery
{
    public function __construct(
        public string $library,
        public string $seasonId,
    ) {
    }
}
