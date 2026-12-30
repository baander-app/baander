<?php

declare(strict_types=1);

namespace App\SpokenAudio\Domain\ValueObject;

use App\SpokenAudio\Domain\Service\WebAddress;

/** What a source says of a podcast show; null where it says nothing. */
final readonly class ShowFacts
{
    /** The address of a feed that is longer is left out, because a part of it leads nowhere. */
    private const int ADDRESS_LENGTH = 2000;

    public function __construct(
        public ?string $title = null,
        public ?string $author = null,
        public ?string $description = null,
        public ?string $feedUrl = null,
    ) {}

    /** Takes from the next source what this one does not say. */
    public function completedFrom(self $next): self
    {
        return new self($this->title ?? $next->title, $this->author ?? $next->author, $this->description ?? $next->description, $this->feedUrl ?? $next->feedUrl);
    }

    /** @param list<ShowField> $fields the fields to take from the other facts, also when these say nothing there */
    public function replacedBy(self $other, array $fields): self
    {
        $values = [];
        foreach ($fields as $field) {
            if ($field !== ShowField::Cover) {
                $values[$field->value] = $other->{$field->value};
            }
        }

        return clone($this, $values);
    }

    /** Leaves the address of a feed out of what members read. */
    public function withoutFeed(?string $feed): self
    {
        return new self(
            WebAddress::withoutFeed($this->title, $feed),
            WebAddress::withoutFeed($this->author, $feed),
            WebAddress::withoutFeed($this->description, $feed),
            $this->feedUrl,
        );
    }

    /** Shortens what a file says to the length that a show keeps. */
    public function cut(): self
    {
        $text = static fn (?string $text, int $length): ?string => $text === null ? null : mb_substr($text, 0, $length);

        return new self(
            $text($this->title, BookFacts::LINE_LENGTH),
            $text($this->author, BookFacts::LINE_LENGTH),
            $text($this->description, BookFacts::DESCRIPTION_LENGTH),
            mb_strlen($this->feedUrl ?? '') > self::ADDRESS_LENGTH ? null : $this->feedUrl,
        );
    }

    /** @return array<string, string> without what the source does not say */
    public function toArray(): array
    {
        return array_filter(get_object_vars($this), is_string(...));
    }

    /** @param array<string, mixed> $facts what toArray() gave */
    public static function fromArray(array $facts): self
    {
        return new self(...$facts);
    }
}
