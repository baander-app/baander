<?php

declare(strict_types=1);

namespace App\UserPreference\Domain\Model;

final readonly class AudioResolution
{
    public function __construct(
        public ?AudioChoice $remembered,
        public ?string $trackKey,
        public string $source,
    ) {
    }
}
