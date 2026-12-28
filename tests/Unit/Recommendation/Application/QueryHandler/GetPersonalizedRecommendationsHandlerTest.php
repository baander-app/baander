<?php

declare(strict_types=1);

namespace App\Tests\Unit\Recommendation\Application\QueryHandler;

use App\Catalog\Application\Port\SongAvailabilityPortInterface;
use App\Catalog\Domain\Model\Song;
use App\Catalog\Domain\Repository\SongRepositoryInterface;
use App\Recommendation\Application\Port\RecommendationPublicIdentityInterface;
use App\Recommendation\Application\Query\GetPersonalizedRecommendationsQuery;
use App\Recommendation\Application\QueryHandler\GetPersonalizedRecommendationsHandler;
use App\Recommendation\Domain\Model\Recommendation;
use App\Recommendation\Domain\Repository\RecommendationRepositoryInterface;
use App\Shared\Domain\Model\Uuid;
use PHPUnit\Framework\TestCase;

final class GetPersonalizedRecommendationsHandlerTest extends TestCase
{
    public function testAggregatesAndEnrichesPersonalizedSongRecommendations(): void
    {
        $userId = Uuid::v7();
        $albumId = Uuid::v7();

        $song = Song::create(
            album: $albumId,
            title: 'Test Song',
            path: '/library/test-song.mp3',
            size: 1000,
            mimeType: 'audio/mpeg',
            length: 180.0,
            track: 1,
            disc: 1,
            year: 2024,
        );
        $targetId = $song->getId()->toString();

        // Two strategies pointing at the same target exercise both the
        // aggregation-by-target loop and the target-id collection that
        // previously threw "Cannot access offset of type string on string".
        $recommendations = [
            Recommendation::create('song', Uuid::v7()->toString(), 'song', $targetId, 0.6, $userId, 'content'),
            Recommendation::create('song', Uuid::v7()->toString(), 'song', $targetId, 0.4, $userId, 'genre'),
        ];

        $recommendationRepository = $this->createStub(RecommendationRepositoryInterface::class);
        $recommendationRepository
            ->method('findForUser')
            ->willReturn($recommendations);

        $songRepository = $this->createStub(SongRepositoryInterface::class);
        $songRepository
            ->method('findByUuids')
            ->willReturn([$targetId => $song]);

        $identities = $this->createStub(RecommendationPublicIdentityInterface::class);
        $identities->method('publicEntityId')->willReturn('publicReference1234567');
        $availability = $this->createMock(SongAvailabilityPortInterface::class);
        $availability->expects(self::once())->method('forSongs')->with([$song])->willReturn([$targetId => false]);
        $handler = new GetPersonalizedRecommendationsHandler($recommendationRepository, $songRepository, $identities, $availability);

        $query = new GetPersonalizedRecommendationsQuery($userId, 12, 'song');
        $result = $handler($query);

        $this->assertCount(1, $result);
        $this->assertSame($song->getPublicId()->toString(), $result[0]['target_id']);
        $this->assertArrayNotHasKey('id', $result[0]['song']);
        $this->assertSame('publicReference1234567', $result[0]['song']['album_id']);
        $this->assertSame(1.0, $result[0]['total_score']);
        // Highest-scoring strategy ('content' = 0.6) drives the explanation.
        $this->assertSame('Similar sound', $result[0]['explanation']);
        $this->assertSame('Test Song', $result[0]['song']['title']);
        self::assertFalse($result[0]['song']['available']);
    }

    public function testTheReasonsTakeTurnsAlthoughTheirScoresDoNotCompare(): void
    {
        $userId = new Uuid();
        $songs = $byId = [];
        foreach (['genre 1', 'genre 2', 'genre 3', 'sound 1', 'sound 2', 'plays 1'] as $title) {
            $song = Song::create(new Uuid(), $title, '/music/' . $title . '.flac', 1, 'audio/flac');
            $songs[$title] = $song;
            $byId[$song->getId()->toString()] = $song;
        }
        $rows = [];
        foreach (['genre 1' => 1.0, 'genre 2' => 1.0, 'genre 3' => 0.5, 'sound 1' => 0.6, 'sound 2' => 0.4, 'plays 1' => 0.02] as $title => $score) {
            $strategy = ['genre' => 'genre', 'sound' => 'content', 'plays' => 'collaborative'][strtok($title, ' ')];
            $rows[] = Recommendation::create('song', new Uuid()->toString(), 'song', $songs[$title]->getId()->toString(), $score, null, $strategy);
        }
        $recommendations = $this->createStub(RecommendationRepositoryInterface::class);
        $recommendations->method('findForUser')->willReturn($rows);
        $repository = $this->createStub(SongRepositoryInterface::class);
        $repository->method('findByUuids')->willReturn($byId);
        $identities = $this->createStub(RecommendationPublicIdentityInterface::class);
        $identities->method('publicEntityId')->willReturn('publicReference1234567');
        $handler = new GetPersonalizedRecommendationsHandler($recommendations, $repository, $identities, $this->createStub(SongAvailabilityPortInterface::class));

        $result = $handler(new GetPersonalizedRecommendationsQuery($userId, 5, 'song'));

        self::assertSame(['genre 1', 'sound 1', 'plays 1', 'genre 2', 'sound 2'], array_map(static fn (array $row): string => $row['song']['title'], $result));
        self::assertSame(
            ['Same genre style', 'Similar sound', 'Users with similar taste liked this', 'Same genre style', 'Similar sound'],
            array_column($result, 'explanation'),
        );
    }

    public function testHiddenRecommendationIsExcludedBeforeAvailabilityLookup(): void
    {
        $userId = new Uuid();
        $song = Song::create(new Uuid(), 'Hidden song', '/music/hidden.flac', 1, 'audio/flac');
        $recommendations = $this->createStub(RecommendationRepositoryInterface::class);
        $recommendations->method('findForUser')->willReturn([
            Recommendation::create('song', (new Uuid())->toString(), 'song', $song->getId()->toString(), 1.0, $userId, 'content'),
        ]);
        $songs = $this->createStub(SongRepositoryInterface::class);
        $songs->method('findByUuids')->willReturn([$song->getId()->toString() => $song]);
        $identities = $this->createStub(RecommendationPublicIdentityInterface::class);
        $identities->method('publicEntityId')->willReturn(null);
        $availability = $this->createMock(SongAvailabilityPortInterface::class);
        $availability->expects(self::never())->method('forSongs');
        $handler = new GetPersonalizedRecommendationsHandler($recommendations, $songs, $identities, $availability);

        self::assertSame([], $handler(new GetPersonalizedRecommendationsQuery($userId, 12, 'song')));
    }
}
