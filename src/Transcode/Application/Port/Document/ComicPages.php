<?php

declare(strict_types=1);

namespace App\Transcode\Application\Port\Document;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

/** What a comic holds. */
#[Exclude]
final readonly class ComicPages
{
    /**
     * @param list<PageSize> $sizes in pixels, one for each page; empty unless the outcome is `Done`. A page that
     *                              nothing could measure is 0 by 0
     * @param string|null    $info  the bytes of its `ComicInfo.xml`, which nobody has checked yet
     */
    public function __construct(
        public DocumentOutcome $outcome,
        public array $sizes = [],
        public ?string $info = null,
    ) {
    }
}
