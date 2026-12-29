<?php

declare(strict_types=1);

namespace App\SpokenAudio\Domain\ValueObject;

use DateTimeImmutable;

/**
 * What is stored of one member and one book. A book that was not started has no time, a finished one
 * neither; a member who only chose a speed has nothing else.
 */
final readonly class MemberPosition
{
    /**
     * @param ?string $file   null when the file was deleted; the time serves then
     * @param ?int    $offset in milliseconds from the beginning of the file
     * @param ?int    $time   in milliseconds from the beginning of the book
     */
    public function __construct(
        public string $id,
        public string $member,
        public string $book,
        public ?string $file = null,
        public ?int $offset = null,
        public ?int $time = null,
        public ?DateTimeImmutable $observedAt = null,
        public ?DateTimeImmutable $finishedAt = null,
        public ?ListeningSpeed $speed = null,
    ) {}

    public function in(string $book, ?int $time): self
    {
        return clone($this, ['book' => $book, 'time' => $time]);
    }

    public function isStarted(): bool
    {
        return $this->time !== null;
    }

    public function isFinished(): bool
    {
        return $this->finishedAt !== null;
    }
}
