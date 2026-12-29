<?php

declare(strict_types=1);

namespace App\Catalog\Application\Service\MusicBrainzMatch;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

/** What an album's files name their release by. */
#[Exclude]
final readonly class ReleaseTags
{
    /**
     * @param string|null  $releaseId      the release's MusicBrainz ID
     * @param list<string> $catalogNumbers as the label prints them
     */
    public function __construct(
        public ?string $releaseId = null,
        public ?string $barcode = null,
        public array $catalogNumbers = [],
    ) {
    }

    public function nameARelease(): bool
    {
        return $this->releaseId !== null || $this->barcode !== null || $this->catalogNumbers !== [];
    }
}
