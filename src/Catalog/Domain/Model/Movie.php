<?php

declare(strict_types=1);

namespace App\Catalog\Domain\Model;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use DateTimeImmutable;
use InvalidArgumentException;

final class Movie
{
    private const array LOCKABLE_FIELDS = [
        'title', 'year', 'summary', 'overview', 'tagline', 'runtime', 'rating',
        'originalLanguage', 'releaseDate', 'posterUrl', 'backdropUrl',
    ];

    /** Fields an administrator may explicitly clear; post-processing never needs to clear a title. */
    private const array CLEARABLE_FIELDS = [
        'year', 'summary', 'overview', 'tagline', 'runtime', 'rating', 'originalLanguage', 'releaseDate',
    ];

    private function __construct(
        private MovieState $state,
    ) {
    }

    public static function create(
        Uuid $libraryId,
        string $title,
        ?int $year = null,
        ?string $summary = null,
    ): self {
        if (trim($title) === '') {
            throw new InvalidArgumentException('Movie title cannot be empty.');
        }

        return new self(new MovieState(
            id: new Uuid(),
            publicId: new PublicId(),
            libraryId: $libraryId,
            title: $title,
            year: $year,
            summary: $summary,
            createdAt: new DateTimeImmutable(),
            updatedAt: new DateTimeImmutable(),
        ));
    }

    public static function reconstitute(MovieState $state): self
    {
        return new self($state);
    }

    /** @param array<string, string> $externalIds */
    public function match(string $provider, string $providerId, array $externalIds, bool $handMatched = false): void
    {
        if (trim($provider) === '' || trim($providerId) === '') {
            throw new InvalidArgumentException('A movie match requires a provider and its entry ID.');
        }
        $this->state->matchedProvider = $provider;
        $this->state->providerId = $providerId;
        $this->state->externalIds = $externalIds;
        $this->state->handMatched = $handMatched;
        $this->state->updatedAt = new DateTimeImmutable();
    }

    public function getMatchedProvider(): ?string
    {
        return $this->state->matchedProvider;
    }

    public function getProviderId(): ?string
    {
        return $this->state->providerId;
    }

    /** @return array<string, string> */
    public function getExternalIds(): array
    {
        return $this->state->externalIds;
    }

    public function isHandMatched(): bool
    {
        return $this->state->handMatched;
    }

    /**
     * @param list<string> $clearFields nullable metadata fields to clear before applying supplied values
     */
    public function edit(
        ?string $title = null,
        ?int $year = null,
        ?string $summary = null,
        ?string $overview = null,
        ?string $tagline = null,
        ?int $runtime = null,
        ?float $rating = null,
        ?string $originalLanguage = null,
        ?string $releaseDate = null,
        array $clearFields = [],
    ): void {
        $clear = [];
        foreach ($clearFields as $field) {
            if (!in_array($field, self::CLEARABLE_FIELDS, true)) {
                throw new InvalidArgumentException(sprintf('Field "%s" cannot be cleared.', $field));
            }
            $clear[$field] = true;
        }

        if ($title !== null && trim($title) === '') {
            throw new InvalidArgumentException('Movie title cannot be empty.');
        }
        if ($runtime !== null && $runtime < 0) {
            throw new InvalidArgumentException('Movie runtime cannot be negative.');
        }
        if ($rating !== null && (!is_finite($rating) || $rating < 0.0 || $rating > 10.0)) {
            throw new InvalidArgumentException('Movie rating must be between 0 and 10.');
        }

        $text = [
            'summary' => $summary,
            'overview' => $overview,
            'tagline' => $tagline,
            'originalLanguage' => $originalLanguage,
        ];
        foreach ($text as $field => $value) {
            if ($value !== null && trim($value) === '') {
                $text[$field] = null;
                $clear[$field] = true;
            }
        }

        $normalizedReleaseDate = null;
        if ($releaseDate !== null) {
            $trimmed = trim($releaseDate);
            if ($trimmed === '') {
                $clear['releaseDate'] = true;
            } else {
                $date = DateTimeImmutable::createFromFormat('!Y-m-d', $trimmed);
                if ($date === false || $date->format('Y-m-d') !== $trimmed) {
                    throw new InvalidArgumentException('Movie release date must be a valid date in YYYY-MM-DD format.');
                }
                $normalizedReleaseDate = $trimmed;
            }
        }

        foreach (array_keys($clear) as $field) {
            match ($field) {
                'year' => $this->state->year = null,
                'summary' => $this->state->summary = null,
                'overview' => $this->state->overview = null,
                'tagline' => $this->state->tagline = null,
                'runtime' => $this->state->runtime = null,
                'rating' => $this->state->rating = null,
                'originalLanguage' => $this->state->originalLanguage = null,
                'releaseDate' => $this->state->releaseDate = null,
            };
        }

        $values = [
            'title' => $title,
            'year' => $year,
            'summary' => $text['summary'],
            'overview' => $text['overview'],
            'tagline' => $text['tagline'],
            'runtime' => $runtime,
            'rating' => $rating,
            'originalLanguage' => $text['originalLanguage'],
            'releaseDate' => $normalizedReleaseDate,
        ];
        foreach ($values as $field => $value) {
            if ($value === null) {
                continue;
            }
            match ($field) {
                'title' => $this->state->title = $value,
                'year' => $this->state->year = $value,
                'summary' => $this->state->summary = $value,
                'overview' => $this->state->overview = $value,
                'tagline' => $this->state->tagline = $value,
                'runtime' => $this->state->runtime = $value,
                'rating' => $this->state->rating = $value,
                'originalLanguage' => $this->state->originalLanguage = $value,
                'releaseDate' => $this->state->releaseDate = $value,
            };
        }

        $touched = array_keys($clear);
        foreach ($values as $field => $value) {
            if ($value !== null) {
                $touched[] = $field;
            }
        }
        foreach (array_unique($touched) as $field) {
            $this->lockField($field);
        }
        $this->state->updatedAt = new DateTimeImmutable();
    }

    public function lockField(string $field): void
    {
        LockedFields::assertLockable(self::LOCKABLE_FIELDS, $field, 'lock');
        if (!in_array($field, $this->state->lockedFields, true)) {
            $this->state->lockedFields[] = $field;
            $this->state->updatedAt = new DateTimeImmutable();
        }
    }

    public function unlockField(string $field): void
    {
        LockedFields::assertLockable(self::LOCKABLE_FIELDS, $field, 'unlock');
        $this->state->lockedFields = array_values(array_filter(
            $this->state->lockedFields,
            static fn (string $locked): bool => $locked !== $field,
        ));
        $this->state->updatedAt = new DateTimeImmutable();
    }

    public function setPosterUrl(?string $posterUrl): void
    {
        $this->state->posterUrl = $posterUrl;
        $this->state->updatedAt = new DateTimeImmutable();
    }

    public function setBackdropUrl(?string $backdropUrl): void
    {
        $this->state->backdropUrl = $backdropUrl;
        $this->state->updatedAt = new DateTimeImmutable();
    }

    public function isFieldLocked(string $field): bool
    {
        return in_array($field, $this->state->lockedFields, true);
    }

    public function updateMetadata(
        ?string $title = null,
        ?int $year = null,
        ?string $summary = null,
        ?string $overview = null,
        ?string $tagline = null,
        ?string $posterUrl = null,
        ?string $backdropUrl = null,
        ?int $runtime = null,
        ?float $rating = null,
        ?string $originalLanguage = null,
        ?int $tmdbCollectionId = null,
        ?string $collectionName = null,
        ?string $releaseDate = null,
    ): void {
        if ($title !== null && !$this->isFieldLocked('title')) {
            if (trim($title) === '') {
                throw new InvalidArgumentException('Movie title cannot be empty.');
            }
            $this->state->title = $title;
        }

        if (!$this->isFieldLocked('year')) {
            $this->state->year = $year ?? $this->state->year;
        }
        if (!$this->isFieldLocked('summary')) {
            $this->state->summary = $summary ?? $this->state->summary;
        }
        if (!$this->isFieldLocked('overview')) {
            $this->state->overview = $overview ?? $this->state->overview;
        }
        if (!$this->isFieldLocked('tagline')) {
            $this->state->tagline = $tagline ?? $this->state->tagline;
        }
        if (!$this->isFieldLocked('posterUrl')) {
            $this->state->posterUrl = $posterUrl ?? $this->state->posterUrl;
        }
        if (!$this->isFieldLocked('backdropUrl')) {
            $this->state->backdropUrl = $backdropUrl ?? $this->state->backdropUrl;
        }
        if (!$this->isFieldLocked('runtime')) {
            $this->state->runtime = $runtime ?? $this->state->runtime;
        }
        if (!$this->isFieldLocked('rating')) {
            $this->state->rating = $rating ?? $this->state->rating;
        }
        if (!$this->isFieldLocked('originalLanguage')) {
            $this->state->originalLanguage = $originalLanguage ?? $this->state->originalLanguage;
        }
        $this->state->tmdbCollectionId = $tmdbCollectionId ?? $this->state->tmdbCollectionId;
        $this->state->collectionName = $collectionName ?? $this->state->collectionName;
        if (!$this->isFieldLocked('releaseDate')) {
            $this->state->releaseDate = $releaseDate ?? $this->state->releaseDate;
        }
        $this->state->updatedAt = new DateTimeImmutable();
    }

    public function updateExternalIds(
        ?int $tmdbId = null,
        ?string $imdbId = null,
    ): void {
        $this->state->tmdbId = $tmdbId ?? $this->state->tmdbId;
        $this->state->imdbId = $imdbId ?? $this->state->imdbId;
        $this->state->updatedAt = new DateTimeImmutable();
    }

    public function addVideo(Uuid $videoId): void
    {
        $idStr = $videoId->toString();
        if (!in_array($idStr, $this->state->videoIds, true)) {
            $this->state->videoIds[] = $idStr;
            $this->state->updatedAt = new DateTimeImmutable();
        }
    }

    public function removeVideo(Uuid $videoId): void
    {
        $idStr = $videoId->toString();
        $this->state->videoIds = array_values(array_filter(
            $this->state->videoIds,
            static fn (string $id): bool => $id !== $idStr,
        ));
        $this->state->updatedAt = new DateTimeImmutable();
    }

    /** @return list<string> */
    public function getLockedFields(): array { return $this->state->lockedFields; }
    public function getId(): Uuid { return $this->state->id; }
    public function getPublicId(): PublicId { return $this->state->publicId; }
    public function getLibraryId(): Uuid { return $this->state->libraryId; }
    public function getTitle(): string { return $this->state->title; }
    public function getYear(): ?int { return $this->state->year; }
    public function getSummary(): ?string { return $this->state->summary; }
    public function getOverview(): ?string { return $this->state->overview; }
    public function getTagline(): ?string { return $this->state->tagline; }
    public function getPosterUrl(): ?string { return $this->state->posterUrl; }
    public function getBackdropUrl(): ?string { return $this->state->backdropUrl; }
    public function getRuntime(): ?int { return $this->state->runtime; }
    public function getRating(): ?float { return $this->state->rating; }
    public function getOriginalLanguage(): ?string { return $this->state->originalLanguage; }
    public function getTmdbId(): ?int { return $this->state->tmdbId; }
    public function getImdbId(): ?string { return $this->state->imdbId; }
    public function getTmdbCollectionId(): ?int { return $this->state->tmdbCollectionId; }
    public function getReleaseDate(): ?string { return $this->state->releaseDate; }
    public function getCollectionName(): ?string { return $this->state->collectionName; }
    /** @return string[] */
    public function getVideoIds(): array { return $this->state->videoIds; }
    /** @return list<string> */
    public function getVideoPublicIds(): array { return $this->state->videoPublicIds; }
    public function getCreatedAt(): DateTimeImmutable { return $this->state->createdAt; }
    public function getUpdatedAt(): DateTimeImmutable { return $this->state->updatedAt; }
    public function getState(): MovieState { return $this->state; }
}
