<?php

declare(strict_types=1);

namespace App\Party\Application\DTO;

/** An item's artwork image as stored. */
final readonly class PartyArtworkFile
{
    public function __construct(
        public string $path,
        public string $mimeType,
    ) {
    }
}
