<?php

declare(strict_types=1);

namespace App\Recommendation\Application\QueryHandler;

use App\Catalog\Domain\Repository\AlbumRepositoryInterface;
use App\Catalog\Domain\Repository\ArtistRepositoryInterface;
use App\Catalog\Domain\Repository\SongRepositoryInterface;
use App\Media\Application\Port\ImagePortInterface;
use App\Recommendation\Application\Port\RecommendationPublicIdentityInterface;
use App\Recommendation\Application\Query\GetRecommendationsForUserQuery;
use App\Recommendation\Domain\Model\Recommendation;
use App\Recommendation\Domain\Repository\RecommendationRepositoryInterface;
use App\Shared\Application\Http\PublicOrigins;
use App\Shared\Domain\Model\Uuid;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

final class GetRecommendationsForUserHandler
{
    public function __construct(
        private readonly RecommendationRepositoryInterface $recommendationRepository,
        private readonly AlbumRepositoryInterface $albumRepository,
        private readonly ArtistRepositoryInterface $artistRepository,
        private readonly SongRepositoryInterface $songRepository,
        private readonly ImagePortInterface $imagePort,
        private readonly RequestStack $requestStack,
        private readonly PublicOrigins $publicOrigins,
        private readonly RecommendationPublicIdentityInterface $identities,
    ) {
    }

    /**
     * @return list<array{
     *     public_id: string, name: string, source_type: string, source_id: string,
     *     target_type: string, target_id: string, score: float, position: int|null,
     *     user_id: string|null, created_at: string, updated_at: string,
     *     sourceName: string|null, targetTitle: string|null,
     *     targetArtistName: string|null, coverImageUrl: string|null
     * }>
     */
    #[AsMessageHandler]
    public function __invoke(GetRecommendationsForUserQuery $query): array
    {
        $recommendations = $this->recommendationRepository->findForUser(
            $query->getUserId(),
            $query->getLimit(),
            $query->administrator,
        ) |> self::eachTargetOnce(...);

        if ($recommendations === []) {
            return [];
        }

        // Separate target and source IDs by type
        $albumIds = [];
        $artistIds = [];
        $songIds = [];
        $coverImageIds = [];
        $sourceAlbumIds = [];
        $sourceArtistIds = [];
        $sourceSongIds = [];

        foreach ($recommendations as $rec) {
            $targetType = (string) $rec->getTargetType();
            $targetId = $rec->getTargetId();
            $sourceType = (string) $rec->getSourceType();
            $sourceId = $rec->getSourceId();

            if ($targetType === 'album') {
                $albumIds[] = new Uuid($targetId);
            } elseif ($targetType === 'artist') {
                $artistIds[] = new Uuid($targetId);
            } elseif ($targetType === 'song') {
                $songIds[] = new Uuid($targetId);
            }

            if ($sourceType === 'album') {
                $sourceAlbumIds[] = new Uuid($sourceId);
            } elseif ($sourceType === 'artist') {
                $sourceArtistIds[] = new Uuid($sourceId);
            } elseif ($sourceType === 'song') {
                $sourceSongIds[] = new Uuid($sourceId);
            }
        }

        // Bulk fetch target entities
        $albums = $albumIds !== [] ? $this->albumRepository->findByUuids($albumIds) : [];
        $artists = $artistIds !== [] ? $this->artistRepository->findByUuids($artistIds) : [];
        $songs = $songIds !== [] ? $this->songRepository->findByUuids($songIds) : [];

        // Bulk fetch source entities for names
        $sourceAlbums = $sourceAlbumIds !== [] ? $this->albumRepository->findByUuids($sourceAlbumIds) : [];
        $sourceArtists = $sourceArtistIds !== [] ? $this->artistRepository->findByUuids($sourceArtistIds) : [];
        $sourceSongs = $sourceSongIds !== [] ? $this->songRepository->findByUuids($sourceSongIds) : [];

        // Collect cover image IDs and album IDs from songs
        $songAlbumIds = [];
        foreach ($songs as $song) {
            $albumId = $song->getAlbumId();
            $songAlbumIds[] = $albumId;
        }

        // Fetch albums for songs (for cover art and artist names)
        $songAlbums = $songAlbumIds !== [] ? $this->albumRepository->findByUuids($songAlbumIds) : [];

        // Collect cover image IDs
        foreach ($albums as $album) {
            $coverId = $album->getCoverImageId();
            if ($coverId !== null) {
                $coverImageIds[] = $coverId;
            }
        }
        foreach ($artists as $artist) {
            $coverId = $artist->getCoverImageId();
            if ($coverId !== null) {
                $coverImageIds[] = $coverId;
            }
        }
        foreach ($songAlbums as $album) {
            $coverId = $album->getCoverImageId();
            if ($coverId !== null) {
                $coverImageIds[] = $coverId;
            }
        }

        // Bulk fetch cover images
        $images = $coverImageIds !== [] ? $this->imagePort->findByUuids($coverImageIds) : [];

        // Get artist names for albums (including song albums)
        $allAlbumIds = [...$albumIds, ...$songAlbumIds];
        $albumArtistNames = $allAlbumIds !== [] ? $this->albumRepository->getArtistNamesForAlbums($allAlbumIds) : [];

        // Build image URL map
        $request = $this->requestStack->getCurrentRequest();
        $baseUrl = $request === null
            ? $this->publicOrigins->primary
            : $this->publicOrigins->forRequest($request);

        $imageUrlMap = [];
        foreach ($images as $image) {
            $imageUrlMap[$image->getId()->toString()] = $baseUrl . '/api/images/' . $image->getPublicId()->toString() . '/file';
        }

        // Enrich recommendations
        $enriched = [];
        foreach ($recommendations as $rec) {
            $resource = $this->identities->project($rec, $query->getUserId(), $query->administrator);
            if ($resource === null) { continue; }
            $targetId = $rec->getTargetId();
            $targetType = (string) $rec->getTargetType();
            $sourceId = $rec->getSourceId();
            $sourceType = (string) $rec->getSourceType();

            // Enrich source name
            if ($sourceType === 'album') {
                $sourceAlbum = $sourceAlbums[$sourceId] ?? null;
                $resource['sourceName'] = $sourceAlbum?->getTitle();
            } elseif ($sourceType === 'artist') {
                $sourceArtist = $sourceArtists[$sourceId] ?? null;
                $resource['sourceName'] = $sourceArtist?->getName();
            } elseif ($sourceType === 'song') {
                $sourceSong = $sourceSongs[$sourceId] ?? null;
                $resource['sourceName'] = $sourceSong?->getTitle();
            } else {
                $resource['sourceName'] = null;
            }

            if ($targetType === 'album') {
                $album = $albums[$targetId] ?? null;
                if ($album !== null) {
                    $resource['targetTitle'] = $album->getTitle();

                    $artistNames = $albumArtistNames[$targetId] ?? [];
                    $resource['targetArtistName'] = $artistNames !== [] ? $artistNames[0]['name'] : null;

                    $coverId = $album->getCoverImageId();
                    $resource['coverImageUrl'] = $coverId !== null && isset($imageUrlMap[$coverId->toString()])
                        ? $imageUrlMap[$coverId->toString()]
                        : null;
                } else {
                    $resource['targetTitle'] = null;
                    $resource['targetArtistName'] = null;
                    $resource['coverImageUrl'] = null;
                }
            } elseif ($targetType === 'artist') {
                $artist = $artists[$targetId] ?? null;
                if ($artist !== null) {
                    $resource['targetTitle'] = $artist->getName();
                    $resource['targetArtistName'] = null;

                    $coverId = $artist->getCoverImageId();
                    $resource['coverImageUrl'] = $coverId !== null && isset($imageUrlMap[$coverId->toString()])
                        ? $imageUrlMap[$coverId->toString()]
                        : null;
                } else {
                    $resource['targetTitle'] = null;
                    $resource['targetArtistName'] = null;
                    $resource['coverImageUrl'] = null;
                }
            } elseif ($targetType === 'song') {
                $song = $songs[$targetId] ?? null;
                if ($song !== null) {
                    $resource['targetTitle'] = $song->getTitle();

                    // Get artist and cover from the song's album
                    $albumId = $song->getAlbumId()->toString();
                    $songAlbum = $songAlbums[$albumId] ?? null;

                    if ($songAlbum !== null) {
                        $artistNames = $albumArtistNames[$albumId] ?? [];
                        $resource['targetArtistName'] = $artistNames !== [] ? $artistNames[0]['name'] : null;

                        $coverId = $songAlbum->getCoverImageId();
                        $resource['coverImageUrl'] = $coverId !== null && isset($imageUrlMap[$coverId->toString()])
                            ? $imageUrlMap[$coverId->toString()]
                            : null;
                    } else {
                        $resource['targetArtistName'] = null;
                        $resource['coverImageUrl'] = null;
                    }
                } else {
                    $resource['targetTitle'] = null;
                    $resource['targetArtistName'] = null;
                    $resource['coverImageUrl'] = null;
                }
            } else {
                $resource['targetTitle'] = null;
                $resource['targetArtistName'] = null;
                $resource['coverImageUrl'] = null;
            }

            $enriched[] = $resource;
        }

        return $enriched;
    }

    /**
     * Two reasons may suggest one target for the same source; the first row stands for both. The rows
     * of the member stay.
     *
     * @param list<Recommendation> $recommendations
     *
     * @return list<Recommendation>
     */
    private static function eachTargetOnce(array $recommendations): array
    {
        $seen = $kept = [];
        foreach ($recommendations as $recommendation) {
            $pair = implode(':', [$recommendation->getSourceType(), $recommendation->getSourceId(), $recommendation->getTargetType(), $recommendation->getTargetId()]);
            if (!isset($seen[$pair]) || $recommendation->getUserId() !== null) {
                $kept[] = $recommendation;
            }
            $seen[$pair] = true;
        }

        return $kept;
    }
}
