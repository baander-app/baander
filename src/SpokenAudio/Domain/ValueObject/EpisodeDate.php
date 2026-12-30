<?php

declare(strict_types=1);

namespace App\SpokenAudio\Domain\ValueObject;

use DateTimeImmutable;
use DateTimeZone;

/** When an episode came out. */
final readonly class EpisodeDate
{
    /** The forms in which tags, sidecar files and feeds write a date with its day. */
    private const array FORMATS = [
        '!Y-m-d', '!Ymd', '!Y-m-d\TH', '!Y-m-d\TH:i', '!Y-m-d\TH:iP', '!Y-m-d\TH:i:s', '!Y-m-d\TH:i:sP', '!d M Y H:i O', '!d M Y H:i:s O',
    ];

    /**
     * @param DateTimeImmutable $at  orders the episodes; midnight UTC for a date without a time
     * @param string            $day as the source states it, whatever the time zone of a reader
     */
    private function __construct(
        public DateTimeImmutable $at,
        public string $day,
        public DateSource $source,
    ) {}

    /** Null for a text that states no day, or an impossible one. */
    public static function fromText(?string $text, DateSource $source): ?self
    {
        // The day of the week adds nothing, and a wrong one would move the date.
        $plain = preg_replace(['/^[a-z]{3},\s*/i', '/^(\d{4}-\d\d-\d\d) (?=\d)/', '/(:\d\d)\.\d+/'], ['', '$1T', '$1'], trim($text ?? ''));
        foreach (self::FORMATS as $format) {
            $at = DateTimeImmutable::createFromFormat($format, (string) $plain, new DateTimeZone('UTC'));
            // A day that the month does not have only gives a warning.
            if ($at !== false && DateTimeImmutable::getLastErrors() === false) {
                return self::on($at, $source);
            }
        }

        return null;
    }

    public static function fromTimestamp(int $seconds, DateSource $source): ?self
    {
        return $seconds > 0 && $seconds < 253_402_300_800 ? self::on(new DateTimeImmutable('@' . $seconds), $source) : null;
    }

    /** For an episode of which nothing says when it came out. */
    public static function now(DateTimeImmutable $now): self
    {
        return new self($now->setTimezone(new DateTimeZone('UTC')), $now->format('Y-m-d'), DateSource::File);
    }

    /** Null for a day outside of the years that a podcast can come from. */
    public static function on(DateTimeImmutable $at, DateSource $source): ?self
    {
        return $at->format('Y') >= '1900' && $at->format('Y') <= '9998'
            ? new self($at->setTimezone(new DateTimeZone('UTC')), $at->format('Y-m-d'), $source)
            : null;
    }

    public static function ofYear(?string $text): ?self
    {
        return preg_match('/^\d{4}/', $text ?? '', $match) === 1
            ? self::on(new DateTimeImmutable($match[0] . '-01-01T00:00:00Z'), DateSource::Year)
            : null;
    }

    /** Null when the source states the year alone. */
    public function statedDay(): ?string
    {
        return $this->source === DateSource::Year ? null : $this->day;
    }

    public function year(): int
    {
        return (int) $this->day;
    }

    /** @return array{at: string, day: string, source: string} */
    public function toArray(): array
    {
        return ['at' => $this->at->format(DATE_ATOM), 'day' => $this->day, 'source' => $this->source->value];
    }

    /** @param array{at: string, day: string, source: string} $date what toArray() gave */
    public static function fromArray(array $date): self
    {
        return self::stored(new DateTimeImmutable($date['at']), $date['day'], DateSource::from($date['source']));
    }

    /** @param string $day as `Y-m-d` */
    public static function stored(DateTimeImmutable $at, string $day, DateSource $source): self
    {
        return new self($at->setTimezone(new DateTimeZone('UTC')), $day, $source);
    }
}
