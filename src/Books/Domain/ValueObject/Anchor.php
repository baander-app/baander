<?php

declare(strict_types=1);

namespace App\Books\Domain\ValueObject;

/** A place with the words around it, by which it is found again when the book gets another text or another division. */
final readonly class Anchor
{
    /** In characters, on either side. */
    public const int CONTEXT = 32;

    /**
     * As many behind a place with fewer than CONTEXT before it. The first words of a section are often those of
     * every other one, such as the title of the book.
     */
    public const int BEGINNING = 160;

    /**
     * @param string $numbering of the text that the place counts in, see BookText::numbering()
     * @param string $before    up to CONTEXT characters of the section before the place
     * @param string $after     as many behind it, or up to BEGINNING; for a passage, those behind its end
     * @param ?float $share     of the book before the place, see BookLayout::shareOfAll(); null when it is not known
     */
    public function __construct(
        public Place $place,
        public string $numbering,
        public string $before,
        public string $after,
        public ?float $share = null,
    ) {
    }

    /** @param int $length of a passage that begins at the place, 0 for the place alone */
    public static function in(SectionText $section, Place $place, string $numbering, int $length = 0, ?float $share = null): self
    {
        $start = max(0, $place->character - self::CONTEXT);

        return new self(
            $place,
            $numbering,
            mb_substr($section->text, $start, $place->character - $start),
            mb_substr($section->text, $place->character + $length, self::behind($place)),
            $share,
        );
    }

    private static function behind(Place $place): int
    {
        return $place->character < self::CONTEXT ? self::BEGINNING : self::CONTEXT;
    }

    /**
     * What a person reads behind the place, which tells a bookmark from the others. It ends with a whole word, or with
     * any character in a script without spaces.
     *
     * @param ?string $chapter the heading that a list names already
     *
     * @return ?string null at the end of a section
     */
    public function firstWords(?string $chapter): ?string
    {
        $words = (string) new SectionText($this->after)->prose();
        if ($chapter !== null && str_starts_with($words, $chapter)) {
            $words = mb_substr($words, mb_strlen($chapter)) |> mb_ltrim(...);
        }
        if (mb_strlen($this->after) >= self::behind($this->place)) {
            $space = mb_strrpos($words, ' ');
            $words = ($space === false ? $words : mb_substr($words, 0, $space)) . '…';
        }

        return $words === '' || $words === '…' ? null : $words;
    }
}
