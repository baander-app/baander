<?php

declare(strict_types=1);

namespace App\Reading\Domain\Model;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use DateTimeImmutable;
use InvalidArgumentException;

/** A titled magazine, newspaper or other PDF of a library, which holds its issues. */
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
        $title = trim($title);

        return $title !== '' ? $title : throw new InvalidArgumentException('A publication needs a title.');
    }
}
