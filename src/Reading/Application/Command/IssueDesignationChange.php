<?php

declare(strict_types=1);

namespace App\Reading\Application\Command;

use App\Reading\Application\Exception\InvalidIssueCorrectionException;
use App\Reading\Domain\Service\GivenName;
use App\Reading\Domain\ValueObject\IssueDate;
use App\Reading\Domain\ValueObject\IssueDatePrecision;
use App\Reading\Domain\ValueObject\IssueDesignation;
use InvalidArgumentException;

/** New values for some fields of an issue's designation. Null empties a field; a field left out stays. */
final readonly class IssueDesignationChange
{
    public const array FIELDS = ['date', 'week', 'number', 'year', 'name'];

    /** @param array{date?: ?string, week?: ?int, number?: ?int, year?: ?int, name?: ?string} $fields the date as "2026-12-17" or "2026-12" */
    public function __construct(private array $fields = [])
    {
    }

    public function isEmpty(): bool
    {
        return $this->fields === [];
    }

    /** @throws InvalidIssueCorrectionException when a value is out of range or a week has no year */
    public function applyTo(IssueDesignation $current): IssueDesignation
    {
        $date = array_key_exists('date', $this->fields) ? self::date($this->fields['date']) : $current->date;
        $week = array_key_exists('week', $this->fields) ? $this->fields['week'] : $current->week;
        $number = array_key_exists('number', $this->fields) ? $this->fields['number'] : $current->number;
        $year = array_key_exists('year', $this->fields) ? $this->fields['year'] : $current->year;
        $name = array_key_exists('name', $this->fields) ? $this->fields['name'] : $current->name;
        if ($week !== null) {
            $year ??= self::weekYearOf($date);
        }

        foreach ([
            'year' => static fn (): IssueDesignation => new IssueDesignation(year: $year),
            'week' => static fn (): IssueDesignation => new IssueDesignation(week: $week, year: $year),
            'number' => static fn (): IssueDesignation => new IssueDesignation(number: $number),
            'name' => static fn (): IssueDesignation => new IssueDesignation(name: $name),
        ] as $field => $check) {
            try {
                $check();
            } catch (InvalidArgumentException $error) {
                throw InvalidIssueCorrectionException::because($field, $error);
            }
        }

        return new IssueDesignation($date, $week, $number, $year, $name === null ? null : GivenName::of($name));
    }

    private static function date(?string $date): ?IssueDate
    {
        if ($date === null) {
            return null;
        }
        if (preg_match('/^(\d{4})-(\d{2})(?:-(\d{2}))?$/D', $date, $parts) !== 1) {
            throw InvalidIssueCorrectionException::because('date');
        }

        try {
            return isset($parts[3])
                ? IssueDate::day((int) $parts[1], (int) $parts[2], (int) $parts[3])
                : IssueDate::month((int) $parts[1], (int) $parts[2]);
        } catch (InvalidArgumentException $error) {
            throw InvalidIssueCorrectionException::because('date', $error);
        }
    }

    /** The year that is shown for a dated issue also serves a week that is added to it. */
    private static function weekYearOf(?IssueDate $date): ?int
    {
        return $date === null ? null : (int) $date->firstDay->format($date->precision === IssueDatePrecision::Day ? 'o' : 'Y');
    }
}
