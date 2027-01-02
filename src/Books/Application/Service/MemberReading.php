<?php

declare(strict_types=1);

namespace App\Books\Application\Service;

use App\Books\Application\Port\ResolvedBookFile;
use App\Books\Application\Port\StoredPosition;
use App\Books\Application\Query\ReadingProgress;
use App\Books\Application\Query\ReadingState;
use App\Books\Domain\ValueObject\BookLayout;

/** Says where a member stands in the text that is shown now. */
final readonly class MemberReading
{
    public function __construct(private BookPlaces $places)
    {
    }

    public function state(StoredPosition $stored, ResolvedBookFile $file): ReadingState
    {
        // A book that can no longer be read has no places; the stored one waits for a file that can.
        $place = $stored->anchor === null || $file->numbering === null ? null : $this->places->place($file, $stored->anchor);
        $share = $place === null ? null : BookLayout::shareOf($file->layout->charactersBefore($place) + $stored->charactersInSight, $file->layout->characterCount());

        return new ReadingState($place, new ReadingProgress($share, $stored->readAt, $stored->updatedAt));
    }
}
