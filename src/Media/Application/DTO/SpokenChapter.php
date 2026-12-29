<?php

declare(strict_types=1);

namespace App\Media\Application\DTO;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
final readonly class SpokenChapter
{
    /**
     * @param ?string $title   null when nothing names the chapter
     * @param int     $startMs from the beginning of the whole item, whichever file it lies in
     */
    public function __construct(
        public ?string $title,
        public int $startMs,
        public int $endMs,
    ) {}
}
