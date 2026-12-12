<?php

declare(strict_types=1);

namespace App\Party\Infrastructure\Doctrine;

use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Throwable;

/**
 * Recognizes PostgreSQL's refusal of a second live participation for one user: a unique violation
 * of the partial index that allows each user one participation without `left_at`. Two joins of
 * one user to two parties both pass the check for a live participation elsewhere when neither has
 * committed; the index refuses the second insert once the first commits.
 */
final class LiveParticipationViolation
{
    public const string INDEX = 'uniq_party_participants_live';

    public static function matches(Throwable $error): bool
    {
        if (!$error instanceof UniqueConstraintViolationException) {
            return false;
        }
        // pdo_pgsql reports the constraint only in the message, on its first line; the DETAIL line
        // after it holds the row's values.
        preg_match_all('/\w+/', explode("\n", $error->getMessage(), 2)[0], $words);

        return in_array(self::INDEX, $words[0], true);
    }
}
