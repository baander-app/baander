<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\Command;

use App\Shared\Domain\Model\PublicId;

/** Moves the files of the joined book into the other one, which stays, for good. */
final readonly class JoinBooksCommand
{
    public function __construct(public PublicId $book, public PublicId $joined) {}
}
