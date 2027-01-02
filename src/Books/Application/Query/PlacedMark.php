<?php

declare(strict_types=1);

namespace App\Books\Application\Query;

use App\Books\Domain\Model\BookMark;
use App\Books\Domain\ValueObject\Place;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/** A mark where it stands in the text that is shown now. */
#[Exclude]
final readonly class PlacedMark
{
    /**
     * @param ?int    $end     the character behind a highlight, in the same section
     * @param ?string $text    of a highlight as a person reads it
     * @param ?string $words   the first ones behind a bookmark; null for a highlight and at the end of a section
     * @param ?string $chapter null before the first one
     * @param float   $share   of the book before the mark, from 0 to 1
     */
    public function __construct(
        public BookMark $mark,
        public Place $place,
        public ?int $end,
        public ?string $text,
        public ?string $words,
        public ?string $chapter,
        public float $share,
    ) {
    }
}
