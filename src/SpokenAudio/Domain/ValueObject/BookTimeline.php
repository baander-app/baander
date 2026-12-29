<?php

declare(strict_types=1);

namespace App\SpokenAudio\Domain\ValueObject;

/** The files of a book that play, one after the other, as one stretch of time. */
final readonly class BookTimeline
{
    /** @param array<string, int> $lengths in milliseconds by file, in playing order; the caller chooses which ID names a file */
    public function __construct(private array $lengths) {}

    public function isEmpty(): bool
    {
        return $this->lengths === [];
    }

    public function length(): int
    {
        return array_sum($this->lengths);
    }

    /** @return array<string, int> the length of each file, in playing order */
    public function files(): array
    {
        return $this->lengths;
    }

    /** The time in the book of a place in a file, or null when the file does not play. */
    public function timeOf(string $file, int $offset): ?int
    {
        $start = 0;
        foreach ($this->lengths as $name => $length) {
            if ($name === $file) {
                return $start + min(max($offset, 0), $length);
            }
            $start += $length;
        }

        return null;
    }

    /** The end of a file is the beginning of the next one, and a time past the end is the end of the last file. */
    public function placeAt(int $time): ?ListeningPlace
    {
        $last = array_key_last($this->lengths);
        $start = 0;
        foreach ($this->lengths as $file => $length) {
            if ($time < $start + $length || $file === $last) {
                $offset = min(max($time - $start, 0), $length);

                return new ListeningPlace($file, $offset, $start + $offset);
            }
            $start += $length;
        }

        return null;
    }

    /**
     * Where a stored place lies now: in its file, wherever that has moved, or at its time in the book
     * when the file does not play any more.
     */
    public function locate(?string $file, int $offset, int $time): ?ListeningPlace
    {
        return $this->placeAt(($file === null ? null : $this->timeOf($file, $offset)) ?? $time);
    }
}
