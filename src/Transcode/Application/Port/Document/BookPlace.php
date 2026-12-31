<?php

declare(strict_types=1);

namespace App\Transcode\Application\Port\Document;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

/** A place in a book: it stands before the character of that index in the text of the section. */
#[Exclude]
final readonly class BookPlace
{
    public function __construct(public int $section, public int $character)
    {
    }
}
