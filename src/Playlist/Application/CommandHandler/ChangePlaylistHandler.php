<?php

declare(strict_types=1);

namespace App\Playlist\Application\CommandHandler;

use App\Playlist\Application\Command\ChangePlaylistCommand;
use App\Playlist\Application\DTO\PlaylistChange;
use App\Playlist\Application\Exception\PlaylistLimitReachedException;
use App\Playlist\Application\Exception\PlaylistWriteConflictException;
use App\Playlist\Application\PlaylistLimits;
use App\Playlist\Application\Port\PlaylistSongVisibilityInterface;
use App\Playlist\Domain\Model\Playlist;
use App\Playlist\Domain\Repository\PlaylistRepositoryInterface;
use App\Shared\Application\Exception\NotFoundException;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * Changes a playlist's facts and songs in one save. The command names no revision, so a change that
 * another writer overtook is applied again to the playlist as it is then. The places to remove become
 * song IDs before the first attempt: counted again, they could name other songs.
 */
final readonly class ChangePlaylistHandler
{
    private const int ATTEMPTS = 3;

    public function __construct(
        private PlaylistRepositoryInterface $playlists,
        private PlaylistSongVisibilityInterface $visibility,
    ) {
    }

    /**
     * @throws NotFoundException              when the actor neither owns the playlist nor collaborates on it,
     *                                        or no visible song has a removed place
     * @throws AccessDeniedException          when the actor may not make a part of the change
     * @throws PlaylistLimitReachedException  when the playlist would grow past the most songs allowed
     * @throws PlaylistWriteConflictException when other writers overtook every attempt
     */
    #[AsMessageHandler]
    public function __invoke(ChangePlaylistCommand $command): void
    {
        $removed = null;
        for ($attempt = 1; ; ++$attempt) {
            $playlist = $this->playlists->findByPublicId($command->playlistId);
            if ($playlist?->belongsTo($command->actorUuid) !== true) {
                throw new NotFoundException('Playlist not found.');
            }
            $areFactsNew = $this->changeFacts($playlist, $command->change, $command->actorUuid);
            $areSongsNew = false;
            if ($command->change->changesSongs()) {
                $this->assertMayChangeSongs($playlist, $command->actorUuid);
                $removed ??= $this->at($command->change->removedPlaces, $playlist, $command->scope);
                $areSongsNew = $this->changeSongs($playlist, $command, $removed);
            }
            if (!$areFactsNew && !$areSongsNew) {
                return;
            }

            try {
                $this->playlists->save($playlist);

                return;
            } catch (PlaylistWriteConflictException $conflict) {
                if ($attempt === self::ATTEMPTS) {
                    throw $conflict;
                }
            }
        }
    }

    /** A client may send every fact with each edit, so only a different value counts as a change. */
    private function changeFacts(Playlist $playlist, PlaylistChange $change, Uuid $actor): bool
    {
        $name = $change->name ?? $playlist->getName();
        $description = $change->description ?? $playlist->getDescription() ?? '';
        $isPublic = $change->isPublic ?? $playlist->isPublic();
        if ([$name, $description, $isPublic] === [$playlist->getName(), $playlist->getDescription() ?? '', $playlist->isPublic()]) {
            return false;
        }
        if (!$playlist->getUserId()->equals($actor)) {
            throw new AccessDeniedException('Only the owner may change the name, description or visibility of this playlist.');
        }
        $playlist->updateMetadata($name, $description === '' ? null : $description, $isPublic, $playlist->isCollaborative());

        return true;
    }

    private function assertMayChangeSongs(Playlist $playlist, Uuid $actor): void
    {
        if (!$playlist->mayChangeSongs($actor)) {
            throw new AccessDeniedException('Only the owner, or a collaborator while the playlist is collaborative, may change its songs.');
        }
        if ($playlist->isSmart()) {
            throw new AccessDeniedException('The songs of a smart playlist follow its rules.');
        }
    }

    /**
     * @param list<Uuid> $removed
     */
    private function changeSongs(Playlist $playlist, ChangePlaylistCommand $command, array $removed): bool
    {
        $change = $command->change;
        $present = self::byId($playlist->songIds());
        $songs = $change->songs === null
            ? array_diff_key($present, self::byId($removed)) + $this->visible($change->addedSongs, $command->scope)
            : $this->visible($change->songs, $command->scope) + array_diff_key($present, $this->visible($playlist->songIds(), $command->scope));
        if (count($songs) > max(count($present), PlaylistLimits::SONGS_PER_PLAYLIST)) {
            throw PlaylistLimitReachedException::songs();
        }
        if (array_keys($songs) === array_keys($present)) {
            return false;
        }
        $playlist->setSongs($songs);

        return true;
    }

    /**
     * @param list<int> $places counted in the playlist's songs that the scope can read
     *
     * @return list<Uuid>
     */
    private function at(array $places, Playlist $playlist, LibraryReadScope $scope): array
    {
        if ($places === []) {
            return [];
        }
        $songs = $this->visibility->visibleSongs($playlist->songIds(), $scope);

        return array_map(
            static fn (int $place): Uuid => $songs[$place] ?? throw new NotFoundException('The playlist has no song at a place to remove.'),
            $places,
        );
    }

    /**
     * @param list<Uuid> $songs
     *
     * @return array<string, Uuid>
     */
    private function visible(array $songs, LibraryReadScope $scope): array
    {
        return $this->visibility->visibleSongs($songs, $scope) |> self::byId(...);
    }

    /**
     * @param list<Uuid> $songs
     *
     * @return array<string, Uuid>
     */
    private static function byId(array $songs): array
    {
        $byId = [];
        foreach ($songs as $song) {
            $byId[$song->toString()] = $song;
        }

        return $byId;
    }
}
