<?php

declare(strict_types=1);

namespace App\Books\Domain\Model;

use App\Books\Domain\ValueObject\FileContents;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use DateTimeImmutable;

/** A file of the library that holds a book. */
final class BookFile
{
    private function __construct(private BookFileState $state)
    {
    }

    public static function create(
        Uuid $bookId,
        Uuid $libraryId,
        string $path,
        string $relativePath,
        string $hash,
        int $size,
        FileContents $contents,
    ): self {
        $now = new DateTimeImmutable();

        return new self(new BookFileState(
            id: new Uuid(),
            publicId: new PublicId(),
            bookId: $bookId,
            libraryId: $libraryId,
            path: $path,
            relativePath: $relativePath,
            hash: $hash,
            size: $size,
            isPlaced: false,
            contents: $contents,
            createdAt: $now,
            updatedAt: $now,
        ));
    }

    public static function reconstitute(BookFileState $state): self
    {
        return new self($state);
    }

    /** The file got another name or folder. */
    public function relocate(string $path, string $relativePath): void
    {
        $this->state->path = $path;
        $this->state->relativePath = $relativePath;
        $this->state->updatedAt = new DateTimeImmutable();
    }

    /** The file at the path has other contents, or was read again. */
    public function replaceContents(string $hash, int $size, FileContents $contents): void
    {
        $this->state->hash = $hash;
        $this->state->size = $size;
        $this->state->contents = $contents;
        $this->state->updatedAt = new DateTimeImmutable();
    }

    /** Follows its book into the one that has the same text. */
    public function moveTo(Uuid $bookId): void
    {
        $this->state->bookId = $bookId;
        $this->state->updatedAt = new DateTimeImmutable();
    }

    /** Belongs to the book because an administrator said so: no import moves it to another one. */
    public function placeIn(Uuid $bookId): void
    {
        $this->moveTo($bookId);
        $this->state->isPlaced = true;
    }

    public function getId(): Uuid
    {
        return $this->state->id;
    }

    public function getPublicId(): PublicId
    {
        return $this->state->publicId;
    }

    public function getBookId(): Uuid
    {
        return $this->state->bookId;
    }

    public function getPath(): string
    {
        return $this->state->path;
    }

    public function getRelativePath(): string
    {
        return $this->state->relativePath;
    }

    public function getHash(): string
    {
        return $this->state->hash;
    }

    public function isPlaced(): bool
    {
        return $this->state->isPlaced;
    }

    public function getContents(): FileContents
    {
        return $this->state->contents;
    }

    public function getState(): BookFileState
    {
        return $this->state;
    }
}
