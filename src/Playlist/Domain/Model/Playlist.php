<?php

declare(strict_types=1);

namespace App\Playlist\Domain\Model;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use DateTimeImmutable;
use InvalidArgumentException;

final class Playlist
{
    /** @var PlaylistSong[] */
    private array $songs = [];

    /** @var array<string, Uuid> collaborator user id string => id */
    private array $collaboratorIds = [];

    private ?PlaylistPersistenceSnapshot $persistenceSnapshot = null;

    private bool $completeSnapshot = true;

    /**
     * @param array<array-key, mixed> $smartRules
     */
    private function __construct(
        private readonly Uuid $id,
        private readonly PublicId $publicId,
        private readonly Uuid $userId,
        private string $name,
        private ?string $description,
        private bool $isPublic,
        private bool $isCollaborative,
        private bool $isSmart,
        private array $smartRules,
        private readonly DateTimeImmutable $createdAt,
        private DateTimeImmutable $updatedAt,
    ) {
    }

    /**
     * Create a new Playlist aggregate root.
     * @param array<array-key, mixed> $smartRules
     */
    public static function create(
        string $name,
        Uuid $userId,
        ?string $description = null,
        bool $isPublic = false,
        bool $isCollaborative = false,
        bool $isSmart = false,
        array $smartRules = [],
    ): self {
        if (trim($name) === '') {
            throw new InvalidArgumentException('Playlist name cannot be empty.');
        }

        return new self(
            new Uuid(),
            new PublicId(),
            $userId,
            $name,
            $description,
            $isPublic,
            $isCollaborative,
            $isSmart,
            $smartRules,
            new DateTimeImmutable(),
            new DateTimeImmutable(),
        );
    }

    /**
     * Reconstitute a Playlist from persistence.
     *
     * This is intended for use by the repository layer only.
     *
     * @param PlaylistSong[] $songs
     * @param array<array-key, mixed> $smartRules
     * @param list<Uuid> $collaboratorIds
     */
    public static function reconstitute(
        Uuid $id,
        PublicId $publicId,
        Uuid $userId,
        string $name,
        ?string $description,
        bool $isPublic,
        bool $isCollaborative,
        bool $isSmart,
        array $smartRules,
        DateTimeImmutable $createdAt,
        DateTimeImmutable $updatedAt,
        array $songs = [],
        array $collaboratorIds = [],
        int $persistenceVersion = 0,
        bool $complete = true,
    ): self {
        $playlist = new self(
            $id,
            $publicId,
            $userId,
            $name,
            $description,
            $isPublic,
            $isCollaborative,
            $isSmart,
            $smartRules,
            $createdAt,
            $updatedAt,
        );
        $playlist->songs = $songs;
        foreach ($collaboratorIds as $collaboratorId) {
            $playlist->collaboratorIds[$collaboratorId->toString()] = $collaboratorId;
        }

        $playlist->completeSnapshot = $complete;
        if ($complete) {
            $playlist->markPersisted($persistenceVersion);
        }

        return $playlist;
    }

    public function isNew(): bool
    {
        return $this->completeSnapshot && $this->persistenceSnapshot === null;
    }

    public function hasCompleteSnapshot(): bool
    {
        return $this->completeSnapshot;
    }

    public function getPersistenceSnapshot(): ?PlaylistPersistenceSnapshot
    {
        return $this->persistenceSnapshot;
    }

    public function markPersisted(int $version): void
    {
        if (!$this->completeSnapshot) {
            throw new \LogicException('A metadata-only playlist has no complete persistence snapshot.');
        }

        $this->persistenceSnapshot = PlaylistPersistenceSnapshot::capture($version, $this->songs, $this->collaboratorIds());
    }

    public function getRevision(): string
    {
        if (!$this->completeSnapshot) {
            throw new \LogicException('A metadata-only playlist has no revision.');
        }

        return ($this->persistenceSnapshot
            ?? PlaylistPersistenceSnapshot::capture(0, $this->songs, $this->collaboratorIds()))->revision();
    }

    /**
     * Update the playlist's metadata. The collaborative flag is the owner's switch for
     * collaborator editing; turning it off keeps the collaborator rows.
     */
    public function updateMetadata(
        string $name,
        ?string $description,
        bool $isPublic,
        bool $isCollaborative,
    ): void {
        if (trim($name) === '') {
            throw new InvalidArgumentException('Playlist name cannot be empty.');
        }

        $this->name = $name;
        $this->description = $description;
        $this->isPublic = $isPublic;
        $this->isCollaborative = $isCollaborative;
        $this->updatedAt = new DateTimeImmutable();
    }

    /**
     * Add a song to the playlist.
     */
    public function addSong(Uuid $songId, int $position): void
    {
        foreach ($this->songs as $existingSong) {
            if ($existingSong->getSongId()->equals($songId)) {
                throw new InvalidArgumentException(
                    sprintf('Song %s already exists in this playlist.', $songId->toString()),
                );
            }
        }

        $this->songs[] = new PlaylistSong($songId, $position);
        $this->updatedAt = new DateTimeImmutable();
    }

    public function appendSong(Uuid $songId): void
    {
        $positions = array_map(static fn (PlaylistSong $song): int => $song->getPosition(), $this->songs);
        $this->addSong($songId, $positions === [] ? 0 : max($positions) + 1);
    }

    /**
     * Remove a song from the playlist.
     */
    public function removeSong(Uuid $songId): void
    {
        $this->setSongs(array_filter($this->songIds(), static fn (Uuid $id): bool => !$id->equals($songId)));
    }

    /**
     * Place the listed songs first, in the given order, and keep every other entry
     * after them in its stored order. Positions are renumbered from zero. An id that
     * is not in the playlist, or is listed again, is ignored.
     *
     * @param Uuid[] $songIds
     */
    public function reorderSongs(array $songIds): void
    {
        $present = $this->songIds();
        $presentIds = array_map(static fn (Uuid $songId): string => $songId->toString(), $present) |> array_flip(...);
        $listed = array_filter($songIds, static fn (Uuid $songId): bool => isset($presentIds[$songId->toString()]));

        $this->setSongs([...$listed, ...$present]);
    }

    /**
     * Make the given songs the playlist's entries, each once, in the given order.
     *
     * @param Uuid[] $songIds
     */
    public function setSongs(array $songIds): void
    {
        $songs = [];
        foreach ($songIds as $songId) {
            $songs[$songId->toString()] ??= new PlaylistSong($songId, count($songs));
        }
        $this->songs = array_values($songs);
        $this->updatedAt = new DateTimeImmutable();
    }

    /**
     * Remove all songs from the playlist.
     */
    public function clearSongs(): void
    {
        $this->songs = [];
        $this->updatedAt = new DateTimeImmutable();
    }

    /**
     * Update smart playlist rules.
     * @param array<array-key, mixed> $rules
     */
    public function updateSmartRules(array $rules): void
    {
        if (!$this->isSmart) {
            throw new InvalidArgumentException('Cannot set smart rules on a non-smart playlist.');
        }

        $this->smartRules = $rules;
        $this->updatedAt = new DateTimeImmutable();
    }

    /**
     * Give a user editing rights while the playlist is collaborative. Adding a user
     * twice changes nothing; the owner cannot be their own collaborator.
     */
    public function addCollaborator(Uuid $userId): void
    {
        if ($userId->equals($this->userId)) {
            throw new InvalidArgumentException('The playlist owner cannot be added as a collaborator.');
        }
        if (isset($this->collaboratorIds[$userId->toString()])) {
            return;
        }

        $this->collaboratorIds[$userId->toString()] = $userId;
        $this->updatedAt = new DateTimeImmutable();
    }

    /**
     * Remove a user's collaborator row. Removing a user who is not a collaborator changes nothing.
     */
    public function removeCollaborator(Uuid $userId): void
    {
        if (!isset($this->collaboratorIds[$userId->toString()])) {
            return;
        }

        unset($this->collaboratorIds[$userId->toString()]);
        $this->updatedAt = new DateTimeImmutable();
    }

    public function isCollaborator(Uuid $userId): bool
    {
        return isset($this->collaboratorIds[$userId->toString()]);
    }

    public function belongsTo(Uuid $userId): bool
    {
        return $this->userId->equals($userId) || $this->isCollaborator($userId);
    }

    public function mayChangeSongs(Uuid $userId): bool
    {
        return $this->userId->equals($userId) || ($this->isCollaborative && $this->isCollaborator($userId));
    }

    /**
     * @return list<Uuid>
     */
    public function collaboratorIds(): array
    {
        return array_values($this->collaboratorIds);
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

    public function getName(): string
    {
        return $this->name;
    }

    public function getDescription(): ?string
    {
        return $this->description;
    }

    public function isPublic(): bool
    {
        return $this->isPublic;
    }

    public function isCollaborative(): bool
    {
        return $this->isCollaborative;
    }

    public function isSmart(): bool
    {
        return $this->isSmart;
    }

    /**
     * @return array<string, mixed>
     */
    public function getSmartRules(): array
    {
        return $this->smartRules;
    }

    /** @return list<Uuid> the songs in their order */
    public function songIds(): array
    {
        return array_map(static fn (PlaylistSong $song): Uuid => $song->getSongId(), $this->songs) |> array_values(...);
    }

    /**
     * @return PlaylistSong[]
     */
    public function getSongs(): array
    {
        return $this->songs;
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
