<?php

declare(strict_types=1);

namespace App\SpokenAudio\Domain\Model;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\SpokenAudio\Domain\ValueObject\AudioFileContents;
use DateTimeImmutable;

/** What the stored files of books and episodes share: a state with the path, the digest and the contents of a file. */
trait KeepsAudioFile
{
    public function relocate(string $path, string $relativePath): bool
    {
        if ($path === $this->state->path) {
            return false;
        }
        $this->state->path = $path;
        $this->state->relativePath = $relativePath;
        $this->state->updatedAt = new DateTimeImmutable();

        return true;
    }

    public function losePath(): void
    {
        $this->state->path = null;
        $this->state->updatedAt = new DateTimeImmutable();
    }

    /**
     * The file at the path has other contents or tags, or was read again.
     *
     * @return bool whether the file changed
     */
    public function replaceContents(string $hash, int $size, AudioFileContents $contents): bool
    {
        if ($hash === $this->state->hash && $contents == $this->state->contents) {
            return false;
        }
        $this->state->hash = $hash;
        $this->state->size = $size;
        $this->state->contents = $contents;
        $this->state->updatedAt = new DateTimeImmutable();

        return true;
    }

    public function getId(): Uuid
    {
        return $this->state->id;
    }

    public function getPublicId(): PublicId
    {
        return $this->state->publicId;
    }

    public function getPath(): ?string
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

    public function getContents(): AudioFileContents
    {
        return $this->state->contents;
    }
}
