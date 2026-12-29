<?php

declare(strict_types=1);

namespace App\Reading\Domain\ValueObject;

use DateTimeImmutable;

/**
 * Orders the issues of one title. Newest first is
 * `ORDER BY sort_date DESC NULLS LAST, sort_number DESC NULLS FIRST`.
 *
 * `number` is set only for an issue that its number orders. With a year, such an issue has the
 * year's start as its date, and a dated issue on that same day comes first because its number is
 * null. Without a year it has no date and follows every dated issue. An empty designation has
 * neither part.
 */
final readonly class IssueSortKey
{
    public function __construct(
        public ?DateTimeImmutable $date,
        public ?int $number,
    ) {}
}
