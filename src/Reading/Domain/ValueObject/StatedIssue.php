<?php

declare(strict_types=1);

namespace App\Reading\Domain\ValueObject;

/**
 * What a comic says of itself in its `ComicInfo.xml`, or by its name. The first is stored with the file, because
 * an issue is named again whenever a file of it is renamed, joined or removed, and none of that reads the file.
 */
final readonly class StatedIssue
{
    /** Forms of one number that taggers write: `#12`, `12/24` and `12 of 24` are 12, `012` is 12, `12.0` is 12, and `1,5` is 1.5. */
    private const array NUMBER_FORMS = [
        '/^#\s*/' => '',
        '~^(\d+)\s*(?:/|of|af)\s*\d+$~iD' => '$1',
        '/^(-?\d+),(\d+)$/D' => '$1.$2',
        '/^0+(?=\d)/' => '',
        '/^(\d+)\.0+$/D' => '$1',
    ];

    /** Such as "12", "12.5" or "1A". */
    public ?string $number;

    /**
     * @param int|null    $volume the volume, or the year in which the series began
     * @param string|null $name   the name of the story
     * @param int|null    $year   null beside a date
     * @param bool        $isChapter whether its number counts on through the volumes that collect it, as in manga
     */
    public function __construct(
        public ?string $series = null,
        ?string $number = null,
        public ?int $volume = null,
        public ?string $name = null,
        public ?IssueDate $date = null,
        public ?int $year = null,
        public bool $rightToLeft = false,
        public bool $isChapter = false,
    ) {
        $this->number = $number === null ? null : preg_replace(array_keys(self::NUMBER_FORMS), array_values(self::NUMBER_FORMS), $number);
    }

    /** Fills the fields that say nothing from another statement: the name of the file, or another file of the issue. */
    public function completedFrom(self $other): self
    {
        $date = match (true) {
            $other->date === null => $this->date,
            $this->date !== null => $this->date->isCompletedBy($other->date) ? $other->date : $this->date,
            // A date does not stand beside another year.
            default => $this->year === null || $this->year === (int) $other->date->firstDay->format('Y') ? $other->date : null,
        };
        // `Sample Tales v03` has the volume for its number, and a file that states the volume alone says the same.
        $isNumber = $this->number === null && $other->number === (string) $this->volume;

        return new self(
            series: $this->series ?? $other->series,
            number: $this->number ?? $other->number,
            volume: $isNumber ? null : $this->volume ?? $other->volume,
            name: $this->name ?? $other->name,
            date: $date,
            year: $date === null ? $this->year ?? $other->year : null,
            rightToLeft: $this->rightToLeft || $other->rightToLeft,
            isChapter: $this->isChapter || $other->isChapter,
        );
    }

    /** @param array<string, mixed> $stored as toArray() gave it */
    public static function fromStored(array $stored): self
    {
        return new self(
            series: $stored['series'] ?? null,
            number: $stored['number'] ?? null,
            volume: $stored['volume'] ?? null,
            name: $stored['name'] ?? null,
            date: isset($stored['date'], $stored['precision']) ? IssueDate::fromStored($stored['date'], $stored['precision']) : null,
            year: $stored['year'] ?? null,
            rightToLeft: $stored['rightToLeft'] ?? false,
            isChapter: $stored['chapter'] ?? false,
        );
    }

    /** @return array<string, bool|int|string> the fields that hold something; never empty, so that it is a JSON object */
    public function toArray(): array
    {
        return array_filter([
            'series' => $this->series,
            'number' => $this->number,
            'volume' => $this->volume,
            'name' => $this->name,
            'date' => $this->date?->toString(),
            'precision' => $this->date?->precision->value,
            'year' => $this->year,
            'chapter' => $this->isChapter ?: null,
        ], static fn (bool|int|string|null $value): bool => $value !== null) + ['rightToLeft' => $this->rightToLeft];
    }
}
