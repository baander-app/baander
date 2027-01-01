<?php

declare(strict_types=1);

namespace App\Library\Domain\Model;

use App\Shared\Domain\ValueObject\FilesystemType;
use App\Library\Domain\ValueObject\LibraryPath;
use App\Library\Domain\ValueObject\LibrarySlug;
use App\Library\Domain\ValueObject\LibraryType;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\Model\PublicId;
use DateTimeImmutable;
use InvalidArgumentException;

/**
 * A media library. Its discovery status and last scan time are read-only here: the scan claim
 * (LibraryRepositoryInterface::claimScan() and the methods after it) sets them, so that
 * concurrent scans and saves cannot overwrite each other's status.
 */
final class Library
{
    private function __construct(
        private LibraryState $state,
    ) {
    }

    public static function create(
        string $name,
        LibrarySlug $slug,
        LibraryPath $path,
        LibraryType $type,
        FilesystemType $filesystemType,
        int $sortOrder = 0,
    ): self {
        self::assertNamed($name);

        return new self(new LibraryState(
            id: new Uuid(),
            publicId: new PublicId(),
            name: $name,
            slug: $slug,
            path: $path,
            type: $type,
            filesystemType: $filesystemType,
            sortOrder: $sortOrder,
        ));
    }

    /**
     * A library whose files the server gets and keeps itself, in a folder that has the library's
     * public ID as its name.
     *
     * @param LibraryPath $folders holds the folders of all such libraries
     */
    public static function createKept(
        string $name,
        LibrarySlug $slug,
        LibraryPath $folders,
        LibraryType $type,
        int $sortOrder = 0,
    ): self {
        self::assertNamed($name);
        if ($type !== LibraryType::Podcast) {
            throw new InvalidArgumentException('Bånder can keep only podcasts itself. A library of another type needs the path of its folder.');
        }
        $publicId = new PublicId();

        return new self(new LibraryState(
            id: new Uuid(),
            publicId: $publicId,
            name: $name,
            slug: $slug,
            path: new LibraryPath($folders->toString() . '/' . $publicId->toString()),
            type: $type,
            filesystemType: FilesystemType::Local,
            sortOrder: $sortOrder,
            kept: true,
        ));
    }

    public static function reconstitute(LibraryState $state): self
    {
        return new self($state);
    }

    public function updateMetadata(
        ?string $name = null,
        ?int $sortOrder = null,
    ): void {
        if ($name !== null) {
            self::assertNamed($name);
            $this->state->name = $name;
        }

        if ($sortOrder !== null) {
            $this->state->sortOrder = $sortOrder;
        }

        $this->state->updatedAt = new DateTimeImmutable();
    }

    public function setIntroAnalysisEnabled(bool $enabled): void
    {
        if ($enabled && $this->state->type !== LibraryType::TvShow) {
            throw new InvalidArgumentException('Intro analysis is only available for TV libraries.');
        }
        $this->state->introAnalysisEnabled = $enabled;
        $this->state->updatedAt = new DateTimeImmutable();
    }

    public function isIntroAnalysisEnabled(): bool
    {
        return $this->state->introAnalysisEnabled;
    }

    /** Whether the server gets and keeps the files itself. A scan never walks the folder of such a library. */
    public function isKept(): bool
    {
        return $this->state->kept;
    }

    private static function assertNamed(string $name): void
    {
        if (trim($name) === '') {
            throw new InvalidArgumentException('Library name cannot be empty.');
        }
    }

    // --- Getters ---

    public function getPublicId(): PublicId { return $this->state->publicId; }

    public function getId(): Uuid { return $this->state->id; }
    public function getName(): string { return $this->state->name; }
    public function getSlug(): LibrarySlug { return $this->state->slug; }
    public function getPath(): LibraryPath { return $this->state->path; }
    public function getType(): LibraryType { return $this->state->type; }
    public function getFilesystemType(): FilesystemType { return $this->state->filesystemType; }
    public function getSortOrder(): int { return $this->state->sortOrder; }
    public function getLastScan(): ?DateTimeImmutable { return $this->state->lastScan; }
    public function getDiscoveryStatus(): ?string { return $this->state->discoveryStatus; }
    public function getCreatedAt(): DateTimeImmutable { return $this->state->createdAt; }
    public function getUpdatedAt(): DateTimeImmutable { return $this->state->updatedAt; }

    public function getState(): LibraryState { return $this->state; }
}
