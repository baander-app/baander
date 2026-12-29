<?php

declare(strict_types=1);

namespace App\Reading\Domain\ValueObject;

use DateTimeImmutable;
use InvalidArgumentException;

/**
 * What names an issue within its title, each statement in a field of its own:
 *
 * - `date`: the day or the month on the issue. Null when only a week or a number is known.
 * - `week`: the ISO week. It always has a `year`.
 * - `number`: the issue number. Without `year` it runs across the years, or its year is unknown.
 * - `year`: the ISO week year of `week`; without a week the year of `number`; alone, the year of
 *   an issue that nothing else names. Null beside a `date` means that only the date states a year.
 *
 * With every field null the issue is unknown.
 */
final readonly class IssueDesignation
{
    private const int FIRST_NUMBER_READ_AS_WEEK = 13;
    private const int LAST_NUMBER_READ_AS_WEEK = 53;
    private const int MAX_NUMBER = 2_147_483_647;

    /** @throws InvalidArgumentException when a field is out of range or a week has no year */
    public function __construct(
        public ?IssueDate $date = null,
        public ?int $week = null,
        public ?int $number = null,
        public ?int $year = null,
    ) {
        if ($year !== null && ($year < 1000 || $year > 9999)) {
            throw new InvalidArgumentException(sprintf('The year %d does not have four digits.', $year));
        }
        if ($week !== null && ($year === null || $week < 1 || $week > self::weeksOf($year))) {
            throw new InvalidArgumentException(sprintf('There is no week %d in the year %s.', $week, $year ?? 'null'));
        }
        if ($number !== null && ($number < 0 || $number > self::MAX_NUMBER)) {
            throw new InvalidArgumentException(sprintf('The issue number %d is out of range.', $number));
        }
    }

    /** @throws InvalidArgumentException when the values are not those of a designation */
    public static function fromStored(?string $date, ?string $precision, ?int $week, ?int $number, ?int $year): self
    {
        if (($date === null) !== ($precision === null)) {
            throw new InvalidArgumentException('An issue date and its precision belong together.');
        }

        return new self(
            $date !== null && $precision !== null ? IssueDate::fromStored($date, $precision) : null,
            $week,
            $number,
            $year,
        );
    }

    /** @return array{date: ?string, precision: ?string, week: ?int, number: ?int, year: ?int} */
    public function toArray(): array
    {
        return [
            'date' => $this->date?->toString(),
            'precision' => $this->date?->precision->value,
            'week' => $this->week,
            'number' => $this->number,
            'year' => $this->year,
        ];
    }

    public function isEmpty(): bool
    {
        return $this->equals(new self());
    }

    public function equals(self $other): bool
    {
        return $this->toArray() === $other->toArray();
    }

    /**
     * Fills the empty fields from a copy that is named differently; fields that are set stay, but
     * a month takes the day of a date within it. When both state a year and the years differ, the
     * copy gives its date only: its week and number would come under the wrong year.
     */
    public function completedFrom(self $copy): self
    {
        $date = $this->date === null || ($copy->date !== null && $this->date->isCompletedBy($copy->date))
            ? $copy->date
            : $this->date;
        if ($this->year !== null && $copy->year !== null && $this->year !== $copy->year) {
            return new self($date, $this->week, $this->number, $this->year);
        }

        return new self(
            $date,
            $this->week ?? $copy->week,
            $this->number ?? $copy->number,
            $this->year ?? $copy->year,
        );
    }

    /**
     * The day; else the Monday of the week; else the first of the month; else, for a number from
     * 13 to 53 with a year, the Monday of that week: a title with more than twelve issues a year is
     * taken for a weekly. Any other number with a year is ordered by number from the year's start.
     */
    public function sortKey(): IssueSortKey
    {
        return match (true) {
            $this->date?->precision === IssueDatePrecision::Day => new IssueSortKey($this->date->firstDay, null),
            $this->week !== null && $this->year !== null => new IssueSortKey(self::monday($this->year, $this->week), null),
            $this->date !== null => new IssueSortKey($this->date->firstDay, null),
            $this->year === null => new IssueSortKey(null, $this->number),
            $this->number >= self::FIRST_NUMBER_READ_AS_WEEK && $this->number <= self::LAST_NUMBER_READ_AS_WEEK
                => new IssueSortKey(self::monday($this->year, $this->number), null),
            default => new IssueSortKey(self::startOf($this->year), $this->number),
        };
    }

    private static function weeksOf(int $year): int
    {
        // 28 December always lies in the last ISO week of its year.
        return (int) new DateTimeImmutable(sprintf('%d-12-28', $year))->format('W');
    }

    private static function monday(int $year, int $week): DateTimeImmutable
    {
        return new DateTimeImmutable('1970-01-01T00:00:00Z')->setISODate($year, $week);
    }

    /** No later than any date of the calendar year or of the ISO week year, whichever starts first. */
    private static function startOf(int $year): DateTimeImmutable
    {
        return min(self::monday($year, 1), new DateTimeImmutable(sprintf('%d-01-01T00:00:00Z', $year)));
    }
}
