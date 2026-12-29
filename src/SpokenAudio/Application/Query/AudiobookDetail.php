<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\Query;

use App\SpokenAudio\Domain\ValueObject\BookField;
use App\SpokenAudio\Domain\ValueObject\Chapter;

final readonly class AudiobookDetail
{
    /**
     * @param list<Chapter>             $chapters  with times from the beginning of the book
     * @param list<AudiobookFileDetail> $files     in playing order, then those that do not play
     * @param list<BookField>           $corrected the fields that an administrator corrected
     */
    public function __construct(
        public AudiobookSummary $summary,
        public array $chapters,
        public array $files,
        public array $corrected,
    ) {}
}
