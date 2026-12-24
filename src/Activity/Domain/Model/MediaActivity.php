<?php

declare(strict_types=1);

namespace App\Activity\Domain\Model;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use DateTimeImmutable;
use InvalidArgumentException;

final class MediaActivity
{
    private function __construct(
        private readonly Uuid $id,
        private readonly PublicId $publicId,
        private readonly Uuid $userId,
        private string $activityType,
        private ?Uuid $songId,
        private ?Uuid $albumId,
        private ?Uuid $artistId,
        private ?Uuid $movieId,
        private int $playCount,
        private ?DateTimeImmutable $lastPlayedAt,
        private ?string $lastPlatform,
        private ?string $lastPlayer,
        private readonly DateTimeImmutable $createdAt,
        private DateTimeImmutable $updatedAt,
    ) {
    }

    /**
     * Create a new MediaActivity aggregate root.
     */
    public static function create(
        Uuid $userId,
        string $activityType,
        ?Uuid $songId = null,
        ?Uuid $albumId = null,
        ?Uuid $artistId = null,
        ?Uuid $movieId = null,
    ): self {
        $validTypes = ['play', 'skip'];

        if (!in_array($activityType, $validTypes, true)) {
            throw new InvalidArgumentException(
                sprintf('Invalid activity type "%s". Must be one of: %s', $activityType, implode(', ', $validTypes)),
            );
        }

        return new self(
            new Uuid(),
            new PublicId(),
            $userId,
            $activityType,
            $songId,
            $albumId,
            $artistId,
            $movieId,
            0,
            null,
            null,
            null,
            new DateTimeImmutable(),
            new DateTimeImmutable(),
        );
    }

    /**
     * Reconstitute a MediaActivity from persistence.
     *
     * This is intended for use by the repository layer only.
     */
    public static function reconstitute(
        Uuid $id,
        PublicId $publicId,
        Uuid $userId,
        string $activityType,
        ?Uuid $songId,
        ?Uuid $albumId,
        ?Uuid $artistId,
        ?Uuid $movieId,
        int $playCount,
        ?DateTimeImmutable $lastPlayedAt,
        ?string $lastPlatform,
        ?string $lastPlayer,
        DateTimeImmutable $createdAt,
        DateTimeImmutable $updatedAt,
    ): self {
        return new self(
            $id,
            $publicId,
            $userId,
            $activityType,
            $songId,
            $albumId,
            $artistId,
            $movieId,
            $playCount,
            $lastPlayedAt,
            $lastPlatform,
            $lastPlayer,
            $createdAt,
            $updatedAt,
        );
    }

    /**
     * Counts a play. A play reported later than it happened keeps its own time, and it leaves the
     * last play as it is when that one is newer. A time in the future counts as now.
     */
    public function recordPlay(?string $platform = null, ?string $player = null, ?DateTimeImmutable $playedAt = null): void
    {
        $now = new DateTimeImmutable();
        $playedAt = min($playedAt ?? $now, $now);
        $this->playCount++;
        $this->updatedAt = $now;
        if ($this->lastPlayedAt !== null && $playedAt < $this->lastPlayedAt) {
            return;
        }
        $this->lastPlayedAt = $playedAt;
        $this->lastPlatform = $platform;
        $this->lastPlayer = $player;
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getPublicId(): PublicId
    {
        return $this->publicId;
    }

    public function getUserId(): Uuid
    {
        return $this->userId;
    }

    public function getActivityType(): string
    {
        return $this->activityType;
    }

    public function getSongId(): ?Uuid
    {
        return $this->songId;
    }

    public function getAlbumId(): ?Uuid
    {
        return $this->albumId;
    }

    public function getArtistId(): ?Uuid
    {
        return $this->artistId;
    }

    public function getMovieId(): ?Uuid
    {
        return $this->movieId;
    }

    public function getPlayCount(): int
    {
        return $this->playCount;
    }

    public function getLastPlayedAt(): ?DateTimeImmutable
    {
        return $this->lastPlayedAt;
    }

    public function getLastPlatform(): ?string
    {
        return $this->lastPlatform;
    }

    public function getLastPlayer(): ?string
    {
        return $this->lastPlayer;
    }

    public function getCreatedAt(): DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getUpdatedAt(): DateTimeImmutable
    {
        return $this->updatedAt;
    }
}
