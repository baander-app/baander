<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\Command;

use App\Shared\Domain\Model\PublicId;

/** Shows a copy of an image file as the cover of a book, for good. */
final readonly class SetBookCoverCommand
{
    public function __construct(public PublicId $book, public string $path) {}
}
