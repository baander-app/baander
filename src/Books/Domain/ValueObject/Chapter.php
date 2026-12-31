<?php

declare(strict_types=1);

namespace App\Books\Domain\ValueObject;

/** An entry of a book's contents. It begins at its place and ends where the next one begins. */
final readonly class Chapter
{
    /**
     * @param int    $depth from 0
     * @param ?Place $place null for a heading that leads nowhere
     */
    public function __construct(public string $title, public int $depth, public ?Place $place)
    {
    }
}
