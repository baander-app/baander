<?php

declare(strict_types=1);

namespace App\Transcode\Application\Port\Document;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

/** An entry of a book's contents. */
#[Exclude]
final readonly class BookChapter
{
    /**
     * @param int            $depth from 0
     * @param BookPlace|null $place null for a heading that leads nowhere
     */
    public function __construct(public string $title, public int $depth, public ?BookPlace $place)
    {
    }
}
