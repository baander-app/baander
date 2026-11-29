<?php

declare(strict_types=1);

namespace App\Catalog\Domain\ValueObject\VideoName;

final readonly class SubtitleSidecarName
{
    public function __construct(
        public string $codec,
        public string $language = 'und',
        public bool $isForced = false,
        public bool $isSdh = false,
    ) {}
}
