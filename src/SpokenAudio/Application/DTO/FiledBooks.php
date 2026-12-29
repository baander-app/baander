<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\DTO;

use App\Shared\Domain\Model\Uuid;

/** What a transaction did with audio files. */
final readonly class FiledBooks
{
    /**
     * @param list<BookCoverSource> $covers       of the books whose files changed
     * @param list<Uuid>            $formerCovers images of books that were removed
     * @param bool                  $held         whether a delete with files holds the library, and nothing was written
     * @param list<string>          $unread       files that have to be read first because no stored file has their contents any more; then nothing was written
     */
    public function __construct(
        public array $covers = [],
        public array $formerCovers = [],
        public bool $held = false,
        public array $unread = [],
    ) {}
}
