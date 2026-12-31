<?php

declare(strict_types=1);

namespace App\Reading\Domain\Service;

use App\Shared\Domain\Service\NameKey;
use Normalizer;

/** Tells which spellings are one title, and which of them to show. */
final readonly class PublicationTitleKey
{
    /** Two titles are one when their keys are equal. */
    public function of(string $title): string
    {
        return NameKey::words($title);
    }

    /** The spelling with more native letters, then the one in mixed case, else the current one. */
    public function preferredSpelling(string $current, string $candidate): string
    {
        return self::spellingRank($candidate) > self::spellingRank($current) ? $candidate : $current;
    }

    /** @return array{int, bool} */
    private static function spellingRank(string $title): array
    {
        $title = (string) Normalizer::normalize($title);

        return [
            (int) preg_match_all('/(?![A-Za-z])\p{L}/u', $title),
            $title !== mb_strtoupper($title) && $title !== mb_strtolower($title),
        ];
    }
}
