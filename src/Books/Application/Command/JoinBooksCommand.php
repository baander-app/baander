<?php

declare(strict_types=1);

namespace App\Books\Application\Command;

use App\Shared\Domain\Model\PublicId;

/** Makes the files of the joined book files of the other one, which stays. */
final readonly class JoinBooksCommand
{
    public function __construct(public PublicId $book, public PublicId $joined)
    {
    }
}
