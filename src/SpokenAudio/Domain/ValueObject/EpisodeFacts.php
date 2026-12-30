<?php

declare(strict_types=1);

namespace App\SpokenAudio\Domain\ValueObject;

use App\SpokenAudio\Domain\Service\WebAddress;

/** What a source says of an episode; null where it says nothing. */
final readonly class EpisodeFacts
{
    /** The longest description, in characters. */
    public const int DESCRIPTION_LENGTH = BookFacts::DESCRIPTION_LENGTH;
    public const int LINE_LENGTH = BookFacts::LINE_LENGTH;
    /** The highest season or episode number, which is that of a year folder with a decimal more. */
    public const int HIGHEST_NUMBER = 99_999;

    /** @param ?string $guid the ID that the feed gives the episode */
    public function __construct(
        public ?string $title = null,
        public ?EpisodeDate $date = null,
        public ?int $season = null,
        public ?int $number = null,
        public ?string $description = null,
        public ?string $guid = null,
    ) {}

    /** Takes from the next source what this one does not say. */
    public function completedFrom(self $next): self
    {
        return new self(
            title: $this->title ?? $next->title,
            date: $this->date ?? $next->date,
            season: $this->season ?? $next->season,
            number: $this->number ?? $next->number,
            description: $this->description ?? $next->description,
            guid: $this->guid ?? $next->guid,
        );
    }

    /** @param list<EpisodeField> $fields the fields to take from the other facts, also when these say nothing there */
    public function replacedBy(self $other, array $fields): self
    {
        $values = [];
        foreach ($fields as $field) {
            $values[$field->value] = $other->{$field->value};
        }

        return clone($this, $values);
    }

    /** Leaves the address of a feed out of what members read. */
    public function withoutFeed(?string $feed): self
    {
        return clone($this, ['title' => WebAddress::withoutFeed($this->title, $feed), 'description' => WebAddress::withoutFeed($this->description, $feed)]);
    }

    /** Shortens what a file says to the length that an episode keeps, and leaves out impossible numbers. */
    public function cut(): self
    {
        $number = static fn (?int $number): ?int => $number !== null && $number >= 0 && $number <= self::HIGHEST_NUMBER ? $number : null;
        $text = static fn (?string $text, int $length): ?string => $text === null ? null : mb_substr($text, 0, $length);

        return new self(
            title: $text($this->title, self::LINE_LENGTH),
            date: $this->date,
            season: $number($this->season),
            number: $number($this->number),
            description: $text($this->description, self::DESCRIPTION_LENGTH),
            guid: $text($this->guid, self::LINE_LENGTH),
        );
    }

    /** @return array<string, mixed> without what the source does not say */
    public function toArray(): array
    {
        return array_filter(['date' => $this->date?->toArray()] + get_object_vars($this), static fn (mixed $value): bool => $value !== null);
    }

    /** @param array<string, mixed> $facts what toArray() gave */
    public static function fromArray(array $facts): self
    {
        return new self(...['date' => isset($facts['date']) ? EpisodeDate::fromArray($facts['date']) : null] + $facts);
    }
}
