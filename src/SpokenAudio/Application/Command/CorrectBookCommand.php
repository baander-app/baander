<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\Command;

use App\Shared\Domain\Model\PublicId;

/** Corrects fields of an audiobook for good: no import changes them afterwards. */
final readonly class CorrectBookCommand
{
    public function __construct(public PublicId $book, public BookChange $change) {}
}
