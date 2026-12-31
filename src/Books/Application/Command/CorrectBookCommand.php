<?php

declare(strict_types=1);

namespace App\Books\Application\Command;

use App\Shared\Domain\Model\PublicId;

final readonly class CorrectBookCommand
{
    public function __construct(public PublicId $book, public BookChange $change)
    {
    }
}
