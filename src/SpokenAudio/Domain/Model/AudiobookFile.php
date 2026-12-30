<?php

declare(strict_types=1);

namespace App\SpokenAudio\Domain\Model;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\SpokenAudio\Domain\Service\BookGrouping;
use App\SpokenAudio\Domain\ValueObject\AudioFileContents;
use App\SpokenAudio\Domain\ValueObject\SpokenAudioFile;
use DateTimeImmutable;

/** An audio file of the library that holds a book or a part of one. */
final class AudiobookFile
{
    private function __construct(private AudiobookFileState $state) {}

    public static function create(
        Uuid $bookId,
        Uuid $libraryId,
        string $path,
        string $relativePath,
        string $hash,
        int $size,
        AudioFileContents $contents,
    ): self {
        $now = new DateTimeImmutable();

        return new self(new AudiobookFileState(
            id: new Uuid(),
            publicId: new PublicId(),
            bookId: $bookId,
            libraryId: $libraryId,
            path: $path,
            relativePath: $relativePath,
            hash: $hash,
            size: $size,
            contents: $contents,
            placed: false,
            position: null,
            createdAt: $now,
            updatedAt: $now,
        ));
    }

    public static function reconstitute(AudiobookFileState $state): self
    {
        return new self($state);
    }

    /**
     * The file got another name or folder.
     *
     * @return bool whether the file changed
     */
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

    /**
     * Another file is at the path now, and nothing tells where this one went. It stays in its book as a
     * file that is gone, until an import finds its audio again.
     */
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

    /** @return bool whether the file changed */
    public function moveTo(Uuid $bookId): bool
    {
        if ($bookId->equals($this->state->bookId)) {
            return false;
        }
        $this->state->bookId = $bookId;
        $this->state->updatedAt = new DateTimeImmutable();

        return true;
    }

    /** Keeps the file in a book for good, whatever its folder and its tags say. */
    public function placeIn(Uuid $bookId): void
    {
        $this->state->bookId = $bookId;
        $this->state->placed = true;
        $this->state->updatedAt = new DateTimeImmutable();
    }

    /** @return bool whether the file changed */
    public function playAt(?int $position): bool
    {
        if ($position === $this->state->position) {
            return false;
        }
        $this->state->position = $position;
        $this->state->updatedAt = new DateTimeImmutable();

        return true;
    }

    /** The file as the rules see it that decide which files are one book. */
    public function forGrouping(): SpokenAudioFile
    {
        $tags = $this->state->contents->tags;

        return new SpokenAudioFile(
            path: $this->state->relativePath,
            album: $tags->album,
            title: $tags->title,
            artist: self::joined($tags->artists),
            albumArtist: self::joined($tags->albumArtists),
            narrator: self::joined($tags->narrators),
            track: $tags->track,
            disc: $tags->disc,
            series: $tags->series,
            part: $tags->part,
            date: $tags->date,
        );
    }

    /** The folder whose files an import has to see together with this one; null for a file without a path. */
    public function getImportFolder(): ?string
    {
        return $this->state->path === null ? null : BookGrouping::importFolder(SpokenAudioFile::folderAbove($this->state->relativePath));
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

    /** Null when another file took it, and where this one went is not known. */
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

    public function isPlaced(): bool
    {
        return $this->state->placed;
    }

    public function getState(): AudiobookFileState
    {
        return $this->state;
    }

    /** @param list<string> $names */
    private static function joined(array $names): ?string
    {
        return $names === [] ? null : implode(', ', $names);
    }
}
