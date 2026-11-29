<?php

declare(strict_types=1);

namespace App\UserPreference\Domain\Model;

final readonly class SubtitleResolution
{
    public function __construct(
        public ?SubtitleChoice $remembered,
        public ?string $trackKey,
        public string $source,
    ) {
    }
}
