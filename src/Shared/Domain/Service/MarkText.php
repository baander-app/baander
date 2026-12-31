<?php

declare(strict_types=1);

namespace App\Shared\Domain\Service;

/** What holds for the text of the marks that a member leaves in an issue or a book. The limits hold for what a member sends. */
final readonly class MarkText
{
    /** In one issue or book. */
    public const int MAX_MARKS = 2000;

    /** In characters. */
    public const int MAX_NOTE_LENGTH = 2000;

    /** Of a highlighted passage, in characters. */
    public const int MAX_PASSAGE_LENGTH = 4000;

    /** What a member sends, without control characters other than tabs and line breaks; null when nothing is left to read. */
    public static function plain(string $written): ?string
    {
        $text = str_replace(["\r\n", "\r"], "\n", $written);
        $text = mb_trim((string) preg_replace('/[^\P{Cc}\t\n]+/u', '', $text));

        return $text === '' ? null : $text;
    }
}
