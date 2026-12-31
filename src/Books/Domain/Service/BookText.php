<?php

declare(strict_types=1);

namespace App\Books\Domain\Service;

use App\Books\Domain\ValueObject\SectionText;

/** Names the texts of books, so that they can be compared without reading them. */
final readonly class BookText
{
    /** In characters. A picture book of a few words, which another one can have too, says nothing by them. */
    private const int SHORTEST = 1000;

    /**
     * Equal for files with the same text in the same order, however they divide it. White space, pictures and
     * invisible characters do not count.
     *
     * @param list<SectionText> $sections
     *
     * @return ?string null for a text that is too short to tell a book by
     */
    public static function digest(array $sections): ?string
    {
        $hash = hash_init('sha256');
        $length = 0;
        foreach ($sections as $section) {
            $letters = (string) preg_replace('/[ \p{Cf}\x{FFFC}]+/u', '', $section->text);
            $length += mb_strlen($letters);
            hash_update($hash, $letters);
        }

        return $length < self::SHORTEST ? null : hash_final($hash);
    }

    /**
     * Equal for files in which every place has the same number.
     *
     * @param list<SectionText> $sections
     */
    public static function numbering(array $sections): string
    {
        $hash = hash_init('sha256');
        foreach ($sections as $section) {
            // Its length in front, because the text can hold any character that would divide the sections.
            hash_update($hash, strlen($section->text) . ':' . $section->text);
        }

        return substr(hash_final($hash), 0, 32);
    }
}
