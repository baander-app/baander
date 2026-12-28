<?php

declare(strict_types=1);

namespace App\Recommendation\Application\QueryHandler;

use App\Catalog\Application\Port\SongAvailabilityPortInterface;
use App\Catalog\Domain\Model\Song;
use App\Catalog\Domain\Repository\SongRepositoryInterface;
use App\Recommendation\Application\Port\RecommendationPublicIdentityInterface;
use App\Recommendation\Application\Query\GetPersonalizedRecommendationsQuery;
use App\Recommendation\Domain\Repository\RecommendationRepositoryInterface;
use App\Recommendation\Domain\ValueObject\RecommendationType;
use App\Shared\Domain\Model\Uuid;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * @phpstan-type RecommendedSong array{public_id: string, title: string, album_id: string, track: int|null, disc: int|null, year: int|null, length: float|null, available: bool}
 */
final class GetPersonalizedRecommendationsHandler
{
    private const STRATEGY_LABELS = [
        'collaborative' => 'Users with similar taste liked this',
        'content' => 'Similar sound',
        'genre' => 'Same genre style',
        'database' => 'From the same album',
    ];

    public function __construct(
        private readonly RecommendationRepositoryInterface $recommendationRepository,
        private readonly SongRepositoryInterface $songRepository,
        private readonly RecommendationPublicIdentityInterface $identities,
        private readonly SongAvailabilityPortInterface $availability,
    ) {
    }

    /** @return list<array{target_id: string, target_type: string, total_score: float, explanation: string, strategies: array<string, float>, song: RecommendedSong}> */
    #[AsMessageHandler]
    public function __invoke(GetPersonalizedRecommendationsQuery $query): array
    {
        $userId = $query->getUserId();
        $limit = $query->getLimit();

        // Get all recommendations for this user (with higher limit to aggregate)
        $allRecommendations = $this->recommendationRepository->findForUser($userId, $limit * 10, $query->administrator);

        // Aggregate by target item
        $aggregated = [];
        foreach ($allRecommendations as $rec) {
            if ((string) $rec->getTargetType() !== $query->getTargetType()) {
                continue;
            }

            $targetId = $rec->getTargetId();
            $strategy = $rec->getName();

            if (!isset($aggregated[$targetId])) {
                $aggregated[$targetId] = [
                    'target_id' => $targetId,
                    'strategies' => [],
                    'total_score' => 0,
                ];
            }

            $aggregated[$targetId]['strategies'][$strategy] = $rec->getScore();
            $aggregated[$targetId]['total_score'] += $rec->getScore();
        }

        uasort($aggregated, fn ($a, $b) => $b['total_score'] <=> $a['total_score']);
        $topItems = array_slice(self::reasonsInTurn($aggregated), 0, $limit, true);

        // Fetch catalog data for recommended items.
        // $topItems is keyed by target_id, so the keys are the ids themselves.
        $itemIds = array_keys($topItems);
        $songs = $this->songRepository->findByUuids(
            array_map(fn ($id) => new Uuid($id), $itemIds)
        );

        $visibleSongs = [];
        $albumPublicIds = [];
        foreach ($topItems as $targetId => $data) {
            $song = $songs[$targetId] ?? null;
            if ($song === null) {
                continue;
            }

            $albumPublicId = $this->identities->publicEntityId('album', $song->getAlbumId()->toString(), $query->getUserId(), $query->administrator);
            if ($albumPublicId === null || $this->identities->publicEntityId('song', $targetId, $query->getUserId(), $query->administrator) === null) { continue; }

            $visibleSongs[$targetId] = $song;
            $albumPublicIds[$targetId] = $albumPublicId;
        }
        $availability = $visibleSongs === [] ? [] : $this->availability->forSongs(array_values($visibleSongs));

        // Build enriched response only for songs visible to this listener.
        $result = [];
        foreach ($topItems as $targetId => $data) {
            $song = $visibleSongs[$targetId] ?? null;
            if ($song === null) {
                continue;
            }

            $result[] = [
                'target_id' => $song->getPublicId()->toString(),
                'target_type' => $query->getTargetType(),
                'total_score' => round($data['total_score'], 3),
                'explanation' => self::STRATEGY_LABELS[self::reasonOf($data['strategies'])] ?? 'Recommended for you',
                'strategies' => $data['strategies'],
                'song' => $this->songToArray($song, $albumPublicIds[$targetId], $availability[$song->getId()->toString()] ?? false),
            ];
        }

        return $result;
    }

    /**
     * The scores of two reasons do not compare: equal genres score 1, and hardly two songs sound the
     * same. So the reasons take turns, each with its best item left.
     *
     * @param array<string, array{target_id: string, strategies: array<string, float>, total_score: float}> $items the best first
     *
     * @return array<string, array{target_id: string, strategies: array<string, float>, total_score: float}>
     */
    private static function reasonsInTurn(array $items): array
    {
        $turns = $places = [];
        foreach ($items as $targetId => ['strategies' => $strategies]) {
            $reason = self::reasonOf($strategies);
            $turns[$targetId] = $places[$reason] = ($places[$reason] ?? 0) + 1;
        }
        asort($turns);

        return array_replace($turns, $items);
    }

    /** @param array<string, float> $strategies */
    private static function reasonOf(array $strategies): string
    {
        return (string) array_search(max($strategies), $strategies, true);
    }

    /** @return RecommendedSong */
    private function songToArray(Song $song, string $albumPublicId, bool $available): array
    {
        return [
            'public_id' => $song->getPublicId()->toString(),
            'available' => $available,
            'title' => $song->getTitle(),
            'album_id' => $albumPublicId,
            'track' => $song->getTrack(),
            'disc' => $song->getDisc(),
            'year' => $song->getYear(),
            'length' => $song->getLength(),
        ];
    }
}
