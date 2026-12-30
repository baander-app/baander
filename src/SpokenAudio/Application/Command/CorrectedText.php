<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\Command;

/** What an administrator typed into a field. */
final readonly class CorrectedText
{
    /** Null for a text that is empty but for spaces. */
    public static function filled(?string $text): ?string
    {
        $text = mb_trim($text ?? '');

        return $text === '' ? null : $text;
    }
}
