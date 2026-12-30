<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\Service;

use App\SpokenAudio\Application\Port\ListeningPositionStoreInterface;
use App\SpokenAudio\Domain\Model\AudiobookFile;
use App\SpokenAudio\Domain\Service\PositionTransfer;
use App\SpokenAudio\Domain\ValueObject\BookTimeline;
use App\SpokenAudio\Domain\ValueObject\MemberPosition;

/** Lets the positions of members follow the files that a filing moved. */
final readonly class PositionsOfBooks
{
    public function __construct(
        private ListeningPositionStoreInterface $positions,
        private PositionTransfer $transfer,
    ) {}

    /**
     * Holds the books whose files change, and the positions in them. Runs before the first row of a file
     * is written: a report holds its book while it waits for a file.
     *
     * @param FilesAtWork<AudiobookFile> $files
     *
     * @return list<MemberPosition>
     */
    public function hold(FilesAtWork $files): array
    {
        $formerBooks = $files->formerOwners();
        $touched = [];
        foreach ([...$files->added(), ...$files->changed()] as $file) {
            $touched[] = $file->getBookId()->toString();
            $touched[] = $formerBooks[$file->getId()->toString()] ?? null;
        }

        // A book that this transaction makes has no positions.
        return array_intersect($touched, $formerBooks) |> array_unique(...) |> array_values(...) |> $this->positions->holdOf(...);
    }

    /**
     * Runs once the files are in their books, and before the emptied books are deleted.
     *
     * @param FilesAtWork<AudiobookFile> $files
     * @param list<MemberPosition> $positions held before
     */
    public function follow(FilesAtWork $files, array $positions): void
    {
        if ($positions === []) {
            return;
        }
        $books = $playing = [];
        foreach ($files->all() as $file) {
            $book = $file->getBookId()->toString();
            $books[$file->getId()->toString()] = $book;
            $position = $file->getState()->position;
            if ($position !== null && $file->getPath() !== null) {
                $playing[$book][$position] = $file;
            }
        }
        $timelines = array_map(static function (array $files): BookTimeline {
            ksort($files);

            return new BookTimeline(array_combine(
                array_map(static fn (AudiobookFile $file): string => $file->getId()->toString(), $files),
                array_map(static fn (AudiobookFile $file): int => $file->getContents()->length, $files),
            ));
        }, $playing);

        [$changed, $dropped] = $this->transfer->of($positions, $files->formerOwners(), $books, $timelines);
        $this->positions->rewrite($changed, $dropped);
    }
}
