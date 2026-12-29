<?php

declare(strict_types=1);

namespace App\Reading\Domain\ValueObject;

use DateTimeImmutable;
use InvalidArgumentException;

/** The day of an issue, or its month: then `firstDay` is the first of that month. */
final readonly class IssueDate
{
    private function __construct(
        public DateTimeImmutable $firstDay,
        public IssueDatePrecision $precision,
    ) {}

    /** @throws InvalidArgumentException when the day does not exist */
    public static function day(int $year, int $month, int $day): self
    {
        return new self(self::midnight($year, $month, $day), IssueDatePrecision::Day);
    }

    /** @throws InvalidArgumentException when the month does not exist */
    public static function month(int $year, int $month): self
    {
        return new self(self::midnight($year, $month, 1), IssueDatePrecision::Month);
    }

    /** @throws InvalidArgumentException unless the date is an ISO date, and the first of its month for a month */
    public static function fromStored(string $isoDate, string $precision): self
    {
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $isoDate, $parts) !== 1) {
            throw new InvalidArgumentException(sprintf('"%s" is no ISO date.', $isoDate));
        }

        $date = match (IssueDatePrecision::tryFrom($precision)) {
            IssueDatePrecision::Day => self::day((int) $parts[1], (int) $parts[2], (int) $parts[3]),
            IssueDatePrecision::Month => self::month((int) $parts[1], (int) $parts[2]),
            null => throw new InvalidArgumentException(sprintf('"%s" is no precision of an issue date.', $precision)),
        };
        if ($date->toString() !== $isoDate) {
            throw new InvalidArgumentException(sprintf('"%s" is not the first day of a month.', $isoDate));
        }

        return $date;
    }

    public function toString(): string
    {
        return $this->firstDay->format('Y-m-d');
    }

    public function equals(self $other): bool
    {
        return $this->precision === $other->precision && $this->toString() === $other->toString();
    }

    /** Whether the other date adds the day that this month leaves open. */
    public function isCompletedBy(self $other): bool
    {
        return $this->precision === IssueDatePrecision::Month
            && $other->precision === IssueDatePrecision::Day
            && $this->firstDay->format('Y-m') === $other->firstDay->format('Y-m');
    }

    private static function midnight(int $year, int $month, int $day): DateTimeImmutable
    {
        if ($year < 1000 || $year > 9999 || !checkdate($month, $day, $year)) {
            throw new InvalidArgumentException(sprintf('There is no day %d-%d-%d.', $year, $month, $day));
        }

        return new DateTimeImmutable(sprintf('%d-%02d-%02dT00:00:00Z', $year, $month, $day));
    }
}
