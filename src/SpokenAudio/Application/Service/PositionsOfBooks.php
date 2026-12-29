<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\Service;

use App\SpokenAudio\Application\Port\ListeningPositionStoreInterface;
use App\SpokenAudio\Domain\Model\AudiobookFile;
use App\SpokenAudio\Domain\Service\PositionTransfer;
use App\SpokenAudio\Domain\ValueObject\BookTimeline;

/** Lets the positions of members follow the files that a filing moved. */
final readonly class PositionsOfBooks
{
    public function __construct(
        private ListeningPositionStoreInterface $positions,
        private PositionTransfer $transfer,
    ) {}

    /**
     * Runs once the files are in their books, and before files and books are deleted: a deletion waits
     * for the reports that hold the row, and they would wait for the positions.
     */
    public function follow(FilesAtWork $files): void
    {
        $formerBooks = $files->formerBooks();
        $books = $playing = [];
        foreach ($files->all() as $file) {
            $book = $file->getBookId()->toString();
            $books[$file->getId()->toString()] = $book;
            $position = $file->getState()->position;
            if ($position !== null) {
                $playing[$book][$position] = $file;
            }
        }

        $touched = array_map(static fn (AudiobookFile $file): string => $file->getId()->toString(), [...$files->added(), ...$files->changed(), ...$files->removed()])
            |> array_flip(...);
        $changedBooks = [...array_values(array_intersect_key($formerBooks, $touched)), ...array_values(array_intersect_key($books, $touched))];
        // A book that this transaction made has no positions.
        $positions = array_intersect($changedBooks, $formerBooks) |> array_unique(...) |> array_values(...) |> $this->positions->holdOf(...);
        if ($positions === []) {
            return;
        }

        $timelines = array_map(static function (array $files): BookTimeline {
            ksort($files);

            return new BookTimeline(array_combine(
                array_map(static fn (AudiobookFile $file): string => $file->getId()->toString(), $files),
                array_map(static fn (AudiobookFile $file): int => $file->getContents()->length, $files),
            ));
        }, $playing);
        [$changed, $dropped] = $this->transfer->of($positions, $formerBooks, $books, $timelines);
        $this->positions->rewrite($changed, $dropped);
    }
}
