<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\Query;

final readonly class AudiobookReview
{
    /**
     * @param ?string $filePublicId null when the reason concerns the whole book
     * @param string  $path         of the file, or of the book's first one, below the folder of the library
     */
    public function __construct(
        public AudiobookSummary $book,
        public ?string $filePublicId,
        public string $path,
        public AudiobookReviewReason $reason,
    ) {}
}
