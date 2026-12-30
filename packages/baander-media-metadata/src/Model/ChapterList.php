<?php

declare(strict_types=1);

namespace Baander\MediaMetadata\Model;

/**
 * Collects the chapters that a file states. No real file reaches the limits; a crafted one of a few kilobytes can state
 * more chapters than the memory of a process holds.
 */
final class ChapterList
{
    private const int MOST_CHAPTERS = 10_000;
    private const int MOST_TITLE_CHARACTERS = 500;
    private const int MOST_TITLE_BYTES = 1_048_576;
    private const float LONGEST_SECONDS = 1000 * 3600.0;

    /** @var list<Chapter> */
    private array $chapters = [];
    private int $titleBytes = 0;
    private bool $isFull = false;

    /**
     * Adds a chapter, unless it begins or ends at an impossible time.
     *
     * @param float $end infinite where the file states none
     *
     * @return bool false once the list takes no more, so that reading on is in vain
     */
    public function add(string $title, float $start, float $end = INF): bool
    {
        $title = mb_substr($title, 0, self::MOST_TITLE_CHARACTERS);
        $this->titleBytes += strlen($title);
        $this->isFull = $this->isFull || $this->titleBytes > self::MOST_TITLE_BYTES || count($this->chapters) === self::MOST_CHAPTERS;
        if (!$this->isFull && $start >= 0.0 && $start < self::LONGEST_SECONDS && $end > $start) {
            $this->chapters[] = new Chapter($title, $start, $end < self::LONGEST_SECONDS ? $end : INF);
        }

        return !$this->isFull;
    }

    /**
     * The chapters in the order of time. One without an end ends where the next one begins, and the last one stays open.
     *
     * @return list<Chapter>
     */
    public function chapters(): array
    {
        $chapters = $this->chapters;
        usort($chapters, static fn (Chapter $one, Chapter $other): int => $one->startSeconds <=> $other->startSeconds);
        foreach ($chapters as $index => $chapter) {
            if (is_infinite($chapter->endSeconds) && isset($chapters[$index + 1])) {
                $chapters[$index] = new Chapter($chapter->title, $chapter->startSeconds, $chapters[$index + 1]->startSeconds);
            }
        }

        return $chapters;
    }
}
