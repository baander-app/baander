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
final class AudiobookFile implements StoredAudio
{
    use KeepsAudioFile;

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
        );
    }

    /** The folder whose files an import has to see together with this one; null for a file without a path. */
    public function getImportFolder(): ?string
    {
        return $this->state->path === null ? null : BookGrouping::importFolder(SpokenAudioFile::folderAbove($this->state->relativePath));
    }

    public function getBookId(): Uuid
    {
        return $this->state->bookId;
    }

    #[\Override]
    public function getOwnerId(): Uuid
    {
        return $this->state->bookId;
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
