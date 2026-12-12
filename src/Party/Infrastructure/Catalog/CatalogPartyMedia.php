<?php

declare(strict_types=1);

namespace App\Party\Infrastructure\Catalog;

use App\Catalog\Application\Dto\PlayableMedia;
use App\Catalog\Application\Port\MemberViewingReadInterface;
use App\Catalog\Application\Port\PlayableMediaReadInterface;
use App\Library\Application\Port\LibraryReadScopeProviderInterface;
use App\Party\Application\DTO\PartyMedia;
use App\Party\Application\DTO\PartyMediaReference;
use App\Party\Application\DTO\PartyMediaType;
use App\Party\Application\Exception\PartyMediaNotFoundException;
use App\Party\Application\Port\PartyMediaPortInterface;
use App\Party\Domain\ValueObject\MediaKind;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;

/**
 * Reads the media through the catalogue's contracts under the member's own library scope. The
 * episodes after one are the catalogue's successor after the end of each file in turn: an
 * episode that shares the file before it plays with that file and is not queued again.
 */
final readonly class CatalogPartyMedia implements PartyMediaPortInterface
{
    public function __construct(
        private PlayableMediaReadInterface $catalog,
        private MemberViewingReadInterface $viewing,
        private LibraryReadScopeProviderInterface $scopes,
    ) {
    }

    public function resolve(Uuid $userId, PartyMediaReference $reference): array
    {
        $scope = $this->scopes->forUser($userId);
        $found = match ($reference->type) {
            PartyMediaType::Video => [$this->catalog->video($reference->id, $scope)],
            PartyMediaType::Episode => [$this->catalog->episode($reference->id, $reference->videoId, $scope)],
            PartyMediaType::Song => [$this->catalog->song($reference->id, $scope)],
            PartyMediaType::Album => $this->catalog->albumSongs($reference->id, $scope) ?? [],
        };
        $kind = $reference->type->mediaKind();
        $playable = array_values(array_filter($found));
        $media = array_map(static fn (PlayableMedia $media): PartyMedia => self::partyMedia($kind, $media), $playable);

        return $media === [] ? throw new PartyMediaNotFoundException() : $media;
    }

    public function followingEpisodes(Uuid $userId, PartyMedia $episode, int $limit): array
    {
        if ($episode->episodeId === null) {
            return [];
        }

        $scope = $this->scopes->forUser($userId);
        $following = [];
        $seen = [$episode->episodeId->toString() => true];
        [$episodeId, $videoId] = [$episode->episodeId, $episode->publicId];
        while (count($following) < $limit) {
            $next = $this->viewing->successor($userId, $episodeId, $videoId, $scope)['fileEndSuccessor'] ?? null;
            if ($next === null || isset($seen[$next['titleId']])) {
                break;
            }

            $seen[$next['titleId']] = true;
            [$episodeId, $videoId] = [PublicId::fromString($next['titleId']), PublicId::fromString($next['videoId'])];
            $media = $this->catalog->episode($episodeId, $videoId, $scope);
            if ($media === null) {
                break;
            }

            $following[] = self::partyMedia(MediaKind::Video, $media);
        }

        return $following;
    }

    private static function partyMedia(MediaKind $kind, PlayableMedia $media): PartyMedia
    {
        return new PartyMedia(
            $kind,
            $media->id,
            $media->publicId,
            $media->title,
            $media->subtitle,
            $media->artwork,
            $media->episodeId,
        );
    }
}
