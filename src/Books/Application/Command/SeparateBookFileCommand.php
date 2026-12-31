<?php

declare(strict_types=1);

namespace App\Books\Application\Command;

use App\Shared\Domain\Model\PublicId;

/** Makes a file of a book a book of its own. */
final readonly class SeparateBookFileCommand
{
    public function __construct(public PublicId $book, public PublicId $file)
    {
    }
}
