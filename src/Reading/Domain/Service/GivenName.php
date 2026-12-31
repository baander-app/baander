<?php

declare(strict_types=1);

namespace App\Reading\Domain\Service;

use Normalizer;

/** The name that a person gives a title or a story. */
final readonly class GivenName
{
    /**
     * In composed form, because the search compares letters in that form.
     *
     * @return string|null null for a name without a visible character, or with a control character, which PostgreSQL
     *                     refuses in part
     */
    public static function of(string $name): ?string
    {
        $isVisible = preg_match('/[^\p{Z}\p{C}]/u', $name) === 1 && preg_match('/\p{Cc}/u', $name) === 0;

        return $isVisible ? Normalizer::normalize($name) |> mb_trim(...) : null;
    }
}
