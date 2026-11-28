<?php

declare(strict_types=1);

namespace App\Tests\Functional\Catalog\Interface\Controller;

use App\Catalog\Application\Model\IntroDecision;
use App\Catalog\Application\Port\IntroDecisionStoreInterface;
use App\Catalog\Domain\Model\TvEpisode;
use App\Catalog\Domain\Model\VideoPlacement;
use App\Catalog\Infrastructure\Doctrine\Entity\TvEpisodeEntity;
use App\Catalog\Infrastructure\Doctrine\Entity\TvSeasonEntity;
use App\Catalog\Infrastructure\Doctrine\Entity\VideoEntity;
use App\Catalog\Infrastructure\Doctrine\Entity\VideoPlacementEntity;
use App\Catalog\Infrastructure\Doctrine\Entity\VideoPlacementEpisodeEntity;
use App\Library\Application\Port\LibraryAccessPortInterface;
use App\Library\Infrastructure\Doctrine\Entity\LibraryEntity;
use App\Library\Infrastructure\Doctrine\Entity\LibraryFileIndexEntity;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Tests\Fixtures\Catalog\TvPlaybackPlacement;
use App\Tests\Functional\TestCase;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;

final class EpisodeIntroAccessTest extends TestCase
{
    /** @return iterable<string, array{string, bool, int}> */
    public static function accessCases(): iterable
    {
        yield 'accessible episode' => ['episode', true, 200];
        yield 'denied episode' => ['episode', false, 404];
        yield 'extra has no episode intro' => ['extra', true, 404];
        yield 'unlinked file has no episode intro' => ['review', true, 404];
    }

    #[DataProvider('accessCases')]
    public function testMemberReadsRequireAnAccessibleEpisodePlacement(string $kind, bool $grant, int $status): void
    {
        $fixture = $this->fixture($kind);
        $member = $this->createTestUser();
        if ($grant) {
            self::getContainer()->get(LibraryAccessPortInterface::class)->grant($member->getId(), $fixture['library']->getId());
        }
        $episode = $fixture['episode']->publicId ?? new PublicId();
        $path = $this->memberPath($episode, $fixture['video']);
        self::assertSame(401, $this->anonymousRequest('GET', $path)->getStatusCode());
        if ($status === 200) {
            $this->client->catchExceptions(false);
        }
        $response = $this->authenticatedRequest('GET', $path, $member);
        self::assertSame($status, $response->getStatusCode(), $response->getContent());
        if ($status === 200) {
            self::assertSame([], $this->assertJsonResponse($response, 200)['data']['segments']);
            self::assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        }
    }

    public function testEveryAdminRouteRejectsMembersAndAnonymousRequests(): void
    {
        $fixture = $this->fixture();
        $admin = $this->createAdminUser();
        $member = $this->createTestUser();
        $base = '/api/admin/library/' . $fixture['library']->getPublicId();
        $seasonPath = $base . '/season/' . $fixture['season']->publicId . '/intro';
        foreach ([
            ['GET', $base . '/intro-analysis', []],
            ['PUT', $base . '/intro-analysis', ['enabled' => true]],
            ['GET', $seasonPath, []],
            ['POST', $seasonPath . '/analyze', []],
            ['PUT', $seasonPath . '/' . $fixture['episode']->publicId . '/placements/' . $fixture['placement']->publicId, ['noIntro' => true]],
        ] as [$method, $path, $body]) {
            self::assertSame(401, $this->anonymousRequest($method, $path, $body)->getStatusCode());
            self::assertSame(403, $this->authenticatedRequest($method, $path, $member, $body)->getStatusCode());
        }
        $settings = $this->assertJsonResponse($this->authenticatedRequest('GET', $base . '/intro-analysis', $admin), 200)['data'];
        self::assertFalse($settings['enabled']);
        self::assertSame((string) $fixture['season']->publicId, $settings['seasons'][0]['seasonId']);
        $row = $this->assertJsonResponse($this->authenticatedRequest('GET', $seasonPath, $admin), 200)['data']['episodes'][0];
        self::assertSame((string) $fixture['episode']->publicId, $row['episodeId']);
        self::assertSame((string) $fixture['video']->getPublicId(), $row['videoFileId']);
        self::assertSame((string) $fixture['placement']->publicId, $row['placementId']);
        $this->assertJsonResponse($this->authenticatedRequest('POST', $seasonPath . '/analyze', $admin), 409);
        $saved = $this->assertJsonResponse($this->authenticatedRequest('PUT', $seasonPath . '/' . $fixture['episode']->publicId . '/placements/' . $fixture['placement']->publicId, $admin, ['noIntro' => true]), 200)['data'];
        self::assertTrue($saved['noIntro']);
        $this->assertJsonResponse($this->authenticatedRequest('PUT', $seasonPath . '/' . $fixture['episode']->publicId . '/placements/' . $fixture['placement']->publicId, $admin, [
            'noIntro' => false,
            'startSeconds' => 80,
            'endSeconds' => 20,
        ]), 422);
        $persisted = $this->assertJsonResponse($this->authenticatedRequest('GET', $seasonPath, $admin), 200)['data']['episodes'][0];
        self::assertTrue($persisted['noIntro']);

    }

    public function testMultiEpisodeFileReturnsBothOccurrencesWithoutMixingAnAlternateEdition(): void
    {
        $fixture = $this->fixture();
        $first = $fixture['episode'];
        $secondDomain = TvEpisode::create($first->series->id, $fixture['season']->id, 2, 'Second');
        $second = new TvEpisodeEntity($first->series, $fixture['season'], $secondDomain->getState());
        $secondLink = new VideoPlacementEpisodeEntity($fixture['placement'], $second, 1);
        $fixture['placement']->episodes->add($secondLink);
        $this->entityManager->persist($second);
        $this->entityManager->persist($secondLink);
        $alternate = $this->edition($fixture, 'alternate.mkv');
        $this->entityManager->flush();
        $admin = $this->createAdminUser();
        $base = '/api/admin/library/' . $fixture['library']->getPublicId() . '/season/' . $fixture['season']->publicId . '/intro/';
        $saved = $this->assertJsonResponse($this->authenticatedRequest('PUT', $base . $first->publicId . '/placements/' . $fixture['placement']->publicId, $admin, [
            'noIntro' => false,
            'startSeconds' => 190,
            'endSeconds' => 270,
        ]), 200)['data'];
        self::assertSame((string) $fixture['placement']->publicId, $saved['placementId']);
        self::assertSame((string) $first->publicId, $saved['episodeId']);
        $this->assertJsonResponse($this->authenticatedRequest('PUT', $base . $second->publicId . '/placements/' . $alternate['link']->placement->publicId, $admin, ['noIntro' => true]), 404);
        $this->save($secondLink, $fixture['video'], 1640000, 1720000);
        $this->save($alternate['link'], $alternate['video'], 10000, 40000);
        $member = $this->createTestUser();
        self::getContainer()->get(LibraryAccessPortInterface::class)->grant($member->getId(), $fixture['library']->getId());

        $segments = $this->assertJsonResponse($this->authenticatedRequest('GET', $this->memberPath($second->publicId, $fixture['video']), $member), 200)['data']['segments'];
        self::assertSame([
            ['episodePublicId' => (string) $first->publicId, 'type' => 'intro', 'start' => 190, 'end' => 270],
            ['episodePublicId' => (string) $second->publicId, 'type' => 'intro', 'start' => 1640, 'end' => 1720],
        ], $segments);
        $alternateSegments = $this->assertJsonResponse($this->authenticatedRequest('GET', $this->memberPath($first->publicId, $alternate['video']), $member), 200)['data']['segments'];
        self::assertSame([['episodePublicId' => (string) $first->publicId, 'type' => 'intro', 'start' => 10, 'end' => 40]], $alternateSegments);
        $this->assertJsonResponse($this->authenticatedRequest('GET', $this->memberPath($second->publicId, $alternate['video']), $member), 404);
    }

    public function testLibraryMembershipDoesNotExposeAnotherLibraryWithTheSameVideo(): void
    {
        $first = $this->fixture();
        $second = $this->fixture(video: $first['video']);
        $this->save($first['link'], $first['video'], 10000, 40000);
        $this->save($second['link'], $second['video'], 100000, 140000);
        $member = $this->createTestUser();
        $otherMember = $this->createTestUser();
        $access = self::getContainer()->get(LibraryAccessPortInterface::class);
        $access->grant($member->getId(), $first['library']->getId());
        $access->grant($otherMember->getId(), $second['library']->getId());

        $this->assertJsonResponse($this->authenticatedRequest('GET', $this->memberPath($second['episode']->publicId, $second['video']), $member), 404);
        $this->assertJsonResponse($this->authenticatedRequest('GET', $this->memberPath($first['episode']->publicId, $first['video']), $otherMember), 404);
        foreach ([[$first, $member, 10], [$second, $otherMember, 100]] as [$fixture, $user, $start]) {
            $segments = $this->assertJsonResponse($this->authenticatedRequest('GET', $this->memberPath($fixture['episode']->publicId, $fixture['video']), $user), 200)['data']['segments'];
            self::assertCount(1, $segments);
            self::assertSame($start, $segments[0]['start']);
        }
    }

    /** @return array{library: LibraryEntity, video: VideoEntity, episode: ?TvEpisodeEntity, season: ?TvSeasonEntity, placement: VideoPlacementEntity, link: ?VideoPlacementEpisodeEntity} */
    private function fixture(string $kind = 'episode', ?VideoEntity $video = null): array
    {
        $directory = '/media/intro-' . bin2hex(random_bytes(8));
        $library = new LibraryEntity('Intro TV', 'intro-' . bin2hex(random_bytes(8)), $directory, 'tv_show', 'local');
        $video ??= new VideoEntity(new PublicId(), $directory . '/episode.mkv', hash('sha256', $directory));
        $video->setProbe(['duration' => 2400]);
        $this->entityManager->persist($library);
        $this->entityManager->persist($video);
        $episode = null;
        $season = null;
        $placement = null;
        foreach (TvPlaybackPlacement::entities($library, $video, $kind, 'episode.mkv') as $entity) {
            $this->entityManager->persist($entity);
            if ($entity instanceof TvEpisodeEntity) {
                $episode = $entity;
            } elseif ($entity instanceof TvSeasonEntity) {
                $season = $entity;
            } elseif ($entity instanceof VideoPlacementEntity) {
                $placement = $entity;
            }
        }
        self::assertInstanceOf(VideoPlacementEntity::class, $placement);
        $this->index($library, $video, 'episode.mkv');
        $this->entityManager->flush();
        $link = $placement->episodes->first() ?: null;

        return compact('library', 'video', 'episode', 'season', 'placement', 'link');
    }

    /** @param array{library: LibraryEntity, video: VideoEntity, episode: TvEpisodeEntity, placement: VideoPlacementEntity} $fixture
     * @return array{video: VideoEntity, link: VideoPlacementEpisodeEntity}
     */
    private function edition(array $fixture, string $name): array
    {
        $video = new VideoEntity(new PublicId(), $fixture['library']->getPath() . '/' . $name, hash('sha256', $name));
        $video->setProbe(['duration' => 2400]);
        $domain = VideoPlacement::create($fixture['library']->getId(), $video->getId(), $name, [], seriesId: $fixture['episode']->series->id);
        $domain->assignEpisodes([$fixture['episode']->id]);
        $placement = new VideoPlacementEntity($fixture['library'], $video, $domain->getState());
        $placement->series = $fixture['episode']->series;
        $link = new VideoPlacementEpisodeEntity($placement, $fixture['episode'], 0);
        $placement->episodes->add($link);
        $this->entityManager->persist($video);
        $this->entityManager->persist($placement);
        $this->index($fixture['library'], $video, $name);

        return compact('video', 'link');
    }

    private function index(LibraryEntity $library, VideoEntity $video, string $name): void
    {
        $this->entityManager->persist(new LibraryFileIndexEntity(
            Uuid::v7(),
            $library->getId(),
            $library->getPath() . '/' . $name,
            $video->getHash(),
            13,
            'mkv',
            1,
            new DateTimeImmutable(),
        ));
    }

    private function save(VideoPlacementEpisodeEntity $link, VideoEntity $video, int $start, int $end): void
    {
        self::assertTrue(self::getContainer()->get(IntroDecisionStoreInterface::class)->saveManual(new IntroDecision(
            $link->id,
            $video->getHash(),
            'test-v1',
            'manual',
            'interval',
            $start,
            $end,
        )));
    }

    private function memberPath(PublicId $episode, VideoEntity $video): string
    {
        return '/api/tv/episodes/' . $episode . '/videos/' . $video->getPublicId() . '/intro-segments';
    }
}
