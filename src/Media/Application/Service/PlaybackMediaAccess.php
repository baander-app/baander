<?php

declare(strict_types=1);

namespace App\Media\Application\Service;

use App\Catalog\Application\Port\VideoPortInterface;
use App\Media\Application\Port\MediaReadScopeProviderInterface;
use App\Media\Application\Port\PlaybackMediaAccessInterface;
use App\Media\Application\Port\SpokenItemsInterface;
use App\Media\Application\Port\StreamPortInterface;
use App\Media\Application\Port\PlaybackMediaUnavailable;
use App\Party\Application\DTO\PartyPlaybackGrant;
use App\Party\Application\Port\PartyPlaybackGrantPortInterface;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;

/** The party's grant is read only after the owner's own libraries refuse, so playback outside a party costs nothing more. */
final readonly class PlaybackMediaAccess implements PlaybackMediaAccessInterface
{
    public function __construct(
        private MediaReadScopeProviderInterface $scopes,
        private StreamPortInterface $streams,
        private VideoPortInterface $videos,
        private PartyPlaybackGrantPortInterface $parties,
        private SpokenItemsInterface $spokenItems,
    ) {}

    public function assertTrackAccess(Uuid $owner, PublicId $track, ?PublicId $party = null): void
    {
        $scope = $this->scopes->forUser($owner);
        $library = $this->streams->getLibraryIdForTrack($track);
        if ($library !== null && $scope->getLibraries()->allows($library)) {
            return;
        }
        $song = $library === null || $party === null ? null : $this->streams->getTrackId($track);
        if ($song === null || $this->parties->grant($owner, $party, $song) === null) {
            throw new PlaybackMediaUnavailable();
        }
    }

    public function assertTracksAccess(Uuid $owner, array $tracks): void
    {
        $scope = $this->scopes->forUser($owner)->getLibraries();
        $libraries = $this->streams->getLibraryIdsForTracks($tracks);
        foreach ($tracks as $track) {
            $library = $libraries[$track->toString()] ?? null;
            if ($library === null || !$scope->allows($library)) {
                throw new PlaybackMediaUnavailable();
            }
        }
    }

    public function assertVideoAccess(Uuid $owner, PublicId $video, ?PublicId $party = null): void
    {
        $this->videoScope($owner, $video, $party);
    }

    public function assertSpokenAccess(Uuid $owner, PublicId $item): void
    {
        $library = $this->spokenItems->libraryOf($item);
        if ($library === null || !$this->scopes->forUser($owner)->getLibraries()->allows($library)) {
            throw new PlaybackMediaUnavailable();
        }
    }

    public function videoScope(Uuid $owner, PublicId $video, ?PublicId $party = null): LibraryReadScope
    {
        $own = $this->scopes->forUser($owner)->getLibraries();
        if ($this->videos->isVisibleByPublicId($video, $own)) {
            return $own;
        }
        $grant = $party === null ? null : $this->videoGrant($owner, $video, $party);

        return $grant === null ? throw new PlaybackMediaUnavailable() : $this->parties->videoScope($grant);
    }

    private function videoGrant(Uuid $owner, PublicId $video, PublicId $party): ?PartyPlaybackGrant
    {
        $id = $this->videos->findByPublicId($video)?->getId();

        return $id === null ? null : $this->parties->grant($owner, $party, $id);
    }
}
