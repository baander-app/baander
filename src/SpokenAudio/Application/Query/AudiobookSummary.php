<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\Query;

use App\SpokenAudio\Domain\ValueObject\BookFacts;

final readonly class AudiobookSummary
{
    /**
     * @param int  $length    in milliseconds
     * @param bool $available whether the last scan found a file of the book
     */
    public function __construct(
        public string $publicId,
        public string $libraryPublicId,
        public BookFacts $facts,
        public int $length,
        public ?string $coverPublicId,
        public bool $available,
    ) {}
}
