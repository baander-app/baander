<?php

declare(strict_types=1);

namespace App\Books\Domain\ValueObject;

/** The text of a section, whose characters are those that a Place counts. */
final readonly class SectionText
{
    /** What stands for a picture. */
    public const string PICTURE = "\u{FFFC}";

    /** What two lines of a narrow list hold, in characters. */
    private const int TWO_LINES = 90;

    /**
     * @param string    $text   one code point for each character: a run of white space is a space, a picture is PICTURE
     * @param list<int> $blocks where a paragraph or another block begins, in ascending order
     */
    public function __construct(public string $text, public array $blocks = [])
    {
    }

    public function slice(int $start, ?int $end = null): self
    {
        $blocks = array_filter($this->blocks, static fn (int $block): bool => $block >= $start && ($end === null || $block < $end));

        return new self(
            mb_substr($this->text, $start, $end === null ? null : $end - $start),
            array_map(static fn (int $block): int => $block - $start, $blocks) |> array_values(...),
        );
    }

    /** What a person reads of it: a line for each block, no pictures. Null when nothing is left. */
    public function prose(): ?string
    {
        $text = trim((string) preg_replace('/ *\n */', "\n", ReadableText::of($this)->text));

        return $text === '' ? null : $text;
    }

    /**
     * What a person reads first behind a character, which tells a bookmark there from the others. It ends with a whole
     * word, or with any character in a script without spaces. The reader of the web app finds the same words itself.
     *
     * @param ?string $chapter the heading that a list names already
     *
     * @return ?string null at the end of the section
     */
    public function firstWords(int $character, ?string $chapter): ?string
    {
        $lines = explode("\n", (string) $this->slice($character, $character + 2 * self::TWO_LINES)->prose());
        if (count($lines) > 1 && $lines[0] === $chapter) {
            array_shift($lines);
        }
        // A picture between two words leaves both spaces.
        $words = (string) preg_replace('/ {2,}/', ' ', implode(' ', $lines));
        if (mb_strlen($words) <= self::TWO_LINES) {
            return $words === '' ? null : $words;
        }
        $space = (int) mb_strrpos(mb_substr($words, 0, self::TWO_LINES + 1), ' ');

        // A space near the beginning is no end of a word in Japanese, where it begins a paragraph.
        return mb_substr($words, 0, $space > self::TWO_LINES / 2 ? $space : self::TWO_LINES) . '…';
    }
}
