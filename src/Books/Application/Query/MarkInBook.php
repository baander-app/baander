<?php

declare(strict_types=1);

namespace App\Books\Application\Query;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
final readonly class MarkInBook
{
    public function __construct(public PlacedMark $mark, public BookSummary $book)
    {
    }
}
