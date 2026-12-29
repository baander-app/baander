<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\Port;

use App\SpokenAudio\Domain\ValueObject\BookTimeline;

interface BookTimelinesInterface
{
    /**
     * What a player gets of each book: the files that can be played and that the last scan found.
     *
     * @param list<string> $books IDs
     *
     * @return array<string, BookTimeline> by the ID of the book, with the public IDs of the files; without books of which nothing plays
     */
    public function of(array $books): array;
}
