<?php

declare(strict_types=1);

namespace App\Auth\Domain\Model;

use DateTimeImmutable;

/** How long a guest account lasts: a day, a week, a month or without end. */
enum GuestAccountExpiry: string
{
    case Day = 'day';
    case Week = 'week';
    case Month = 'month';
    case Never = 'never';

    /** When an account given this much time from the start expires; null when it never does. */
    public function after(DateTimeImmutable $start): ?DateTimeImmutable
    {
        return match ($this) {
            self::Day => $start->modify('+1 day'),
            self::Week => $start->modify('+7 days'),
            self::Month => $start->modify('+1 month'),
            self::Never => null,
        };
    }
}
