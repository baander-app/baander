<?php

declare(strict_types=1);

namespace App\Books\Domain\Service;

use App\Books\Domain\ValueObject\ReadableText;
use App\Books\Domain\ValueObject\SearchPassage;
use App\Books\Domain\ValueObject\SectionText;
use Generator;

/** Divides a section into the passages that a search compares. */
final readonly class SearchPassages
{
    /** In characters, about a printed page. */
    public const int LENGTH = 2000;

    /** What a passage repeats of the one before it, so that a word and a phrase at the border stay whole. */
    public const int REPEATED = 200;

    /** @return Generator<int, SearchPassage> without those that hold no word */
    public static function of(SectionText $section): Generator
    {
        $length = mb_strlen($section->text);
        $start = 0;
        $read = 0;
        $next = 0;
        while (true) {
            // Only what the passage can hold is copied: a section can have millions of characters.
            $window = mb_substr(substr($section->text, $read, 4 * self::LENGTH), 0, self::LENGTH);
            $blocks = [];
            while (isset($section->blocks[$next]) && $section->blocks[$next] <= $start) {
                ++$next;
            }
            for ($index = $next; isset($section->blocks[$index]) && $section->blocks[$index] < $start + self::LENGTH; ++$index) {
                $blocks[] = $section->blocks[$index] - $start;
            }
            $size = $start + self::LENGTH >= $length ? $length - $start : self::cut($window, $blocks);
            $part = new SectionText(
                mb_substr($window, 0, $size),
                array_filter($blocks, static fn (int $block): bool => $block < $size) |> array_values(...),
            );
            $text = ReadableText::of($part);
            if (preg_match('/[\p{L}\p{N}]/u', $text->text) === 1) {
                yield new SearchPassage($start, $start + $size, $text);
            }
            if ($start + $size >= $length) {
                return;
            }
            $repeated = self::repeated($part->text);
            $read += strlen($part->text) - strlen($repeated);
            $start += $size - mb_strlen($repeated);
        }
    }

    /**
     * How much of the window a passage takes that does not reach the end of the section: up to the last block that
     * begins in its second half, else up to its last space, else all of it.
     *
     * @param list<int> $blocks where they begin in the window
     */
    private static function cut(string $window, array $blocks): int
    {
        $half = intdiv(self::LENGTH, 2);
        $block = array_last($blocks);
        if ($block !== null && $block > $half) {
            return $block;
        }
        $space = mb_strrpos($window, ' ');

        return $space !== false && $space > $half ? $space : self::LENGTH;
    }

    /** The end of a passage from the beginning of a word on, where the text has a space for each word. */
    private static function repeated(string $text): string
    {
        $end = mb_substr($text, -self::REPEATED);

        return (string) preg_replace('/^\S{0,60}\s/u', '', $end);
    }
}
