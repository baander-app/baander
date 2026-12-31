<?php

declare(strict_types=1);

namespace App\Books\Application\Query;

use App\Books\Domain\ValueObject\Find;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/** Words that were found in a book, with where they stand in it. */
#[Exclude]
final readonly class PlacedFind
{
    /**
     * @param ?string $chapter null before the first one
     * @param float   $share   of the book before the words, from 0 to 1
     */
    public function __construct(public Find $find, public ?string $chapter, public float $share)
    {
    }
}
