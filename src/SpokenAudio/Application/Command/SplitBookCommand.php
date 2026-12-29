<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\Command;

use App\Shared\Domain\Model\PublicId;

/** Makes some files of a book a book of its own, for good. */
final readonly class SplitBookCommand
{
    /** @param list<PublicId> $files */
    public function __construct(public PublicId $book, public array $files) {}
}
