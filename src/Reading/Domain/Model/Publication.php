<?php

declare(strict_types=1);

namespace App\Reading\Domain\Model;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use DateTimeImmutable;
use InvalidArgumentException;

/** A titled magazine, newspaper, comic or other PDF of a library, which holds its issues. */
final class Publication
{
    private function __construct(private PublicationState $state)
    {
    }

    public static function create(Uuid $libraryId, string $titleKey, string $title): self
    {
        $now = new DateTimeImmutable();

        return new self(new PublicationState(
            id: new Uuid(),
            publicId: new PublicId(),
            libraryId: $libraryId,
            titleKey: $titleKey,
            title: self::named($title),
            titleLocked: false,
            rightToLeft: false,
            directionLocked: false,
            createdAt: $now,
            updatedAt: $now,
        ));
    }

    public static function reconstitute(PublicationState $state): self
    {
        return new self($state);
    }

    /** Takes a better spelling from a file name, unless an administrator named the title. */
    public function respell(string $title): void
    {
        if (!$this->state->titleLocked && $title !== $this->state->title) {
            $this->state->title = self::named($title);
            $this->state->updatedAt = new DateTimeImmutable();
        }
    }

    /** Names the title for good: no file name changes it afterwards. */
    public function rename(string $title): void
    {
        $this->state->title = self::named($title);
        $this->state->titleLocked = true;
        $this->state->updatedAt = new DateTimeImmutable();
    }

    /**
     * Takes from a file that the title is read from right to left, unless an administrator set the direction. A file
     * that says nothing does not turn it back, because many are not marked.
     *
     * @return bool whether the title changed
     */
    public function turnRightToLeft(): bool
    {
        if ($this->state->directionLocked || $this->state->rightToLeft) {
            return false;
        }
        $this->state->rightToLeft = true;
        $this->state->updatedAt = new DateTimeImmutable();

        return true;
    }

    /** Sets the direction for good: no file changes it afterwards. */
    public function setDirection(bool $rightToLeft): void
    {
        $this->state->rightToLeft = $rightToLeft;
        $this->state->directionLocked = true;
        $this->state->updatedAt = new DateTimeImmutable();
    }

    public function isRightToLeft(): bool
    {
        return $this->state->rightToLeft;
    }

    public function getId(): Uuid
    {
        return $this->state->id;
    }

    public function getTitle(): string
    {
        return $this->state->title;
    }

    public function getTitleKey(): string
    {
        return $this->state->titleKey;
    }

    public function getLibraryId(): Uuid
    {
        return $this->state->libraryId;
    }

    public function getState(): PublicationState
    {
        return $this->state;
    }

    private static function named(string $title): string
    {
        $title = mb_trim($title);

        return $title !== '' ? $title : throw new InvalidArgumentException('A publication needs a title.');
    }
}
