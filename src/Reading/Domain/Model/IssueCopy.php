<?php

declare(strict_types=1);

namespace App\Reading\Domain\Model;

use App\Reading\Domain\ValueObject\IssueContents;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use DateTimeImmutable;

/** A file of the library that holds an issue. */
final class IssueCopy
{
    private function __construct(private IssueCopyState $state)
    {
    }

    public static function create(
        Uuid $issueId,
        Uuid $libraryId,
        string $path,
        string $relativePath,
        string $hash,
        int $size,
        bool $nameRead,
        IssueContents $contents,
    ): self {
        $now = new DateTimeImmutable();

        return new self(new IssueCopyState(
            id: new Uuid(),
            publicId: new PublicId(),
            issueId: $issueId,
            libraryId: $libraryId,
            path: $path,
            relativePath: $relativePath,
            hash: $hash,
            size: $size,
            nameRead: $nameRead,
            contents: $contents,
            createdAt: $now,
            updatedAt: $now,
        ));
    }

    public static function reconstitute(IssueCopyState $state): self
    {
        return new self($state);
    }

    /** The file got another name or folder. */
    public function relocate(string $path, string $relativePath, bool $nameRead): void
    {
        $this->state->path = $path;
        $this->state->relativePath = $relativePath;
        $this->state->nameRead = $nameRead;
        $this->state->updatedAt = new DateTimeImmutable();
    }

    /** The file at the path has other contents, or was read again. */
    public function replaceContents(string $hash, int $size, IssueContents $contents, bool $nameRead): void
    {
        $this->state->nameRead = $nameRead;
        $this->state->hash = $hash;
        $this->state->size = $size;
        $this->state->contents = $contents;
        $this->state->updatedAt = new DateTimeImmutable();
    }

    public function moveTo(Uuid $issueId): void
    {
        $this->state->issueId = $issueId;
        $this->state->updatedAt = new DateTimeImmutable();
    }

    public function getId(): Uuid
    {
        return $this->state->id;
    }

    public function getPublicId(): PublicId
    {
        return $this->state->publicId;
    }

    public function getIssueId(): Uuid
    {
        return $this->state->issueId;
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

    public function getContents(): IssueContents
    {
        return $this->state->contents;
    }

    public function getState(): IssueCopyState
    {
        return $this->state;
    }
}
