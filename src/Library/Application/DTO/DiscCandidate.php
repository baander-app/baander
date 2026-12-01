<?php

declare(strict_types=1);

namespace App\Library\Application\DTO;

/** A confined discovery observation; title content and playability still require probing. */
final readonly class DiscCandidate
{
    public function __construct(
        public string $absolutePath,
        public string $relativePath,
        public DiscCandidateKind $kind,
    ) {
    }
}
