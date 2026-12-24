<?php

declare(strict_types=1);

namespace App\Catalog\Application\Port;

use App\Shared\Domain\Model\Uuid;

/** Which albums or songs a Subsonic list holds; a condition left null does not apply. */
final readonly class SubsonicFilter
{
    /**
     * @param int|null    $fromYear the first year, inclusive; an item without a year never matches
     * @param int|null    $toYear   the last year, inclusive
     * @param string|null $genre    a genre's name or slug, in any letter case
     */
    public function __construct(
        public ?int $fromYear = null,
        public ?int $toYear = null,
        public ?string $genre = null,
        public ?Uuid $artist = null,
    ) {
    }
}
