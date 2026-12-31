<?php

declare(strict_types=1);

namespace App\Books\Application\Query;

use App\Books\Domain\ValueObject\Place;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/** Where a member stands in a book, in the count of the text that is shown now. */
#[Exclude]
final readonly class ReadingState
{
    public function __construct(public ?Place $place, public ReadingProgress $progress)
    {
    }
}
