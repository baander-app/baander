<?php

declare(strict_types=1);

namespace App\SpokenAudio\Domain\Service;

use App\SpokenAudio\Domain\ValueObject\BookTimeline;
use App\SpokenAudio\Domain\ValueObject\ListeningPlace;
use App\SpokenAudio\Domain\ValueObject\MemberPosition;
use DateTimeImmutable;

/**
 * Decides where members are in their books after files were filed anew. A position follows its file. A
 * book that went into another one is a part of that one: the member finished the whole when they
 * finished every part.
 */
final readonly class PositionTransfer
{
    /**
     * @param list<MemberPosition>        $positions   all of the books that changed
     * @param array<string, string>       $formerBooks the book of each file before; a new file has none
     * @param array<string, string>       $books       the book of each file now; a removed file has none
     * @param array<string, BookTimeline> $timelines   of the books now, with their files by ID
     *
     * @return array{list<MemberPosition>, list<MemberPosition>} those that changed, and those that went into another one
     */
    public function of(array $positions, array $formerBooks, array $books, array $timelines): array
    {
        $emptied = array_flip($formerBooks) |> (static fn (array $former): array => array_diff_key($former, array_flip($books)));
        $heirs = self::heirs(array_intersect_key($formerBooks, $books), $books, $emptied);
        $parts = array_map(static fn (BookTimeline $timeline): array => self::parts($timeline, $formerBooks), $timelines);

        $stored = $moving = [];
        foreach ($positions as $position) {
            $bookOfFile = $books[$position->file ?? ''] ?? null;
            if (!isset($emptied[$position->book])) {
                $stored[$position->book][$position->member][$position->book] = $position;
                if ($bookOfFile !== null && $bookOfFile !== $position->book) {
                    $moving[] = [$bookOfFile, $position];
                }
            } elseif (($heir = $bookOfFile ?? $heirs[$position->book] ?? null) !== null) {
                $stored[$heir][$position->member][$position->book] = $position;
            }
        }

        $changed = $dropped = [];
        foreach ($moving as [$book, $position]) {
            // A member who already has a position in the other book keeps both.
            if (!isset($stored[$book][$position->member])) {
                $stored[$book][$position->member] = [];
                unset($stored[$position->book][$position->member]);
                $changed[] = self::moved($position, $book, $timelines[$book] ?? new BookTimeline([]));
            }
        }
        foreach ($stored as $book => $ofMembers) {
            $timeline = $timelines[$book] ?? new BookTimeline([]);
            $joined = array_filter($parts[$book] ?? [], static fn (string $former): bool => $former === $book || isset($emptied[$former]), ARRAY_FILTER_USE_KEY);
            $isJoin = array_diff_key($joined, [$book => true]) !== [];
            foreach (array_filter($ofMembers) as $ofParts) {
                $kept = $ofParts[$book] ?? array_first($ofParts);
                $now = $isJoin ? self::joined($kept, $book, $ofParts, $joined, $timeline) : self::moved($kept, $book, $timeline);
                if ($now != $kept) {
                    $changed[] = $now;
                }
                array_push($dropped, ...array_filter($ofParts, static fn (MemberPosition $position): bool => $position !== $kept) |> array_values(...));
            }
        }

        return [$changed, $dropped];
    }

    /**
     * The book that has most of the files of each emptied one.
     *
     * @param array<string, string> $formerBooks by file
     * @param array<string, string> $books       by file
     * @param array<string, mixed>  $emptied     by book
     *
     * @return array<string, string>
     */
    private static function heirs(array $formerBooks, array $books, array $emptied): array
    {
        $counts = [];
        foreach ($formerBooks as $file => $former) {
            if (isset($emptied[$former])) {
                $counts[$former][$books[$file]] = ($counts[$former][$books[$file]] ?? 0) + 1;
            }
        }

        return array_map(static fn (array $count): string => (string) array_search(max($count), $count, true), $counts);
    }

    /**
     * @param array<string, string> $formerBooks by file
     *
     * @return array<string, array<string, int>> the files that came from each book, in the order in which these play
     */
    private static function parts(BookTimeline $timeline, array $formerBooks): array
    {
        $parts = [];
        foreach ($timeline->files() as $file => $length) {
            if (isset($formerBooks[$file])) {
                $parts[$formerBooks[$file]][$file] = $length;
            }
        }

        return $parts;
    }

    /** While its file does not play, a position keeps the time that it had last. */
    private static function moved(MemberPosition $position, string $book, BookTimeline $timeline): MemberPosition
    {
        $time = $position->file === null || $position->offset === null ? null : $timeline->timeOf($position->file, $position->offset);

        return $position->in($book, $time ?? $position->time);
    }

    /**
     * A place in a part is kept, the earliest one first. Without one, a member who finished a part
     * continues where the first part begins that they did not finish; for others the book is new.
     *
     * @param array<string, MemberPosition>     $positions of the member, by the book that is a part now
     * @param array<string, array<string, int>> $parts     the files of each part
     */
    private static function joined(MemberPosition $kept, string $book, array $positions, array $parts, BookTimeline $timeline): MemberPosition
    {
        $place = null;
        $unfinished = array_filter($parts, static fn (string $part): bool => !($positions[$part] ?? null)?->isFinished(), ARRAY_FILTER_USE_KEY);
        $started = array_find_key($unfinished, static fn (array $files, string $part): bool => ($positions[$part] ?? null)?->isStarted() === true);
        if ($started !== null) {
            $position = $positions[$started];
            $place = new BookTimeline($parts[$started])->locate($position->file, $position->offset ?? 0, $position->time ?? 0);
        } elseif ($unfinished !== [] && count($unfinished) < count($parts)) {
            $place = new ListeningPlace((string) array_key_first(array_first($unfinished)), 0, 0);
        }
        $time = $place === null ? null : $timeline->timeOf($place->file, $place->offset);
        $isAtBeginning = $started === null && $time === 0;

        return new MemberPosition(
            $kept->id,
            $kept->member,
            $book,
            $isAtBeginning ? null : $place?->file,
            $isAtBeginning ? null : $place?->offset,
            $isAtBeginning ? null : $time,
            observedAt: self::latest(array_column($positions, 'observedAt')),
            finishedAt: $unfinished === [] ? self::latest(array_column($positions, 'finishedAt')) : null,
            speed: $kept->speed ?? array_column($positions, 'speed') |> array_filter(...) |> array_first(...),
        );
    }

    /** @param list<?DateTimeImmutable> $times */
    private static function latest(array $times): ?DateTimeImmutable
    {
        return array_reduce($times, static fn (?DateTimeImmutable $latest, ?DateTimeImmutable $time): ?DateTimeImmutable => max($latest, $time));
    }
}
