<?php

declare(strict_types=1);

namespace App\Books\Domain\ValueObject;

/** The text of a section, whose characters are those that a Place counts. */
final readonly class SectionText
{
    /** What stands for a picture. */
    public const string PICTURE = "\u{FFFC}";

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
}
