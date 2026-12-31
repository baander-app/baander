<?php

declare(strict_types=1);

namespace App\Books\Domain\ValueObject;

/** A place in a book: it stands before the character of that index in the text of the section. */
final readonly class Place
{
    /**
     * @param int $section   its position in the reading order of the package, from 1
     * @param int $character from 0
     */
    public function __construct(public int $section, public int $character)
    {
    }

    public function isBefore(self $other): bool
    {
        return [$this->section, $this->character] < [$other->section, $other->character];
    }
}
