<?php

declare(strict_types=1);

namespace App\Catalog\Application\Command\Intro;

final readonly class UpdateIntroSettingsCommand
{
    public function __construct(
        public string $library,
        public bool $enabled,
    ) {
    }
}
