<?php

declare(strict_types=1);

namespace App\Books\Domain\ValueObject;

/** A place with the words around it, by which it is found again when the book gets another text or another division. */
final readonly class Anchor
{
    /** In characters, on either side. */
    public const int CONTEXT = 32;

    /**
     * @param string $numbering of the text that the place counts in, see BookText::numbering()
     * @param string $before    up to CONTEXT characters of the section before the place
     * @param string $after     as many behind it; for a passage, those behind its end
     */
    public function __construct(
        public Place $place,
        public string $numbering,
        public string $before,
        public string $after,
    ) {
    }

    /** @param int $length of a passage that begins at the place, 0 for the place alone */
    public static function in(SectionText $section, Place $place, string $numbering, int $length = 0): self
    {
        $start = max(0, $place->character - self::CONTEXT);

        return new self(
            $place,
            $numbering,
            mb_substr($section->text, $start, $place->character - $start),
            mb_substr($section->text, $place->character + $length, self::CONTEXT),
        );
    }
}
