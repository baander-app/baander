<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\Query;

use App\SpokenAudio\Domain\ValueObject\BookTimeline;
use App\SpokenAudio\Domain\ValueObject\Chapter;

final readonly class ListenedBookDetail
{
    /**
     * @param BookTimeline  $timeline the files that play now, by their public IDs
     * @param list<Chapter> $chapters with times in the timeline
     */
    public function __construct(
        public ListenedBook $book,
        public BookTimeline $timeline,
        public array $chapters,
    ) {}
}
