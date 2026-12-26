<?php

declare(strict_types=1);

namespace App\Tests\Functional\Activity;

use App\Activity\Application\CommandHandler\RecordVideoProgressHandler;
use App\Activity\Application\CommandHandler\SetWatchedHandler;
use App\Activity\Application\Port\ViewingMemberLockInterface;
use App\Activity\Application\Port\ViewingStatePortInterface;
use App\Activity\Application\Settings\ActivitySettingDefinitions;
use App\Activity\Domain\Repository\ResumePositionRepositoryInterface;
use App\Activity\Domain\Repository\WatchedMarkRepositoryInterface;
use App\Auth\Domain\Model\User;
use App\Catalog\Domain\Model\TvEpisode;
use App\Catalog\Domain\Model\TvSeason;
use App\Catalog\Domain\Model\TvSeries;
use App\Catalog\Domain\Model\VideoPlacement;
use App\Catalog\Domain\ValueObject\VideoName\ExtraKind;
use App\Catalog\Infrastructure\Doctrine\Entity\TvEpisodeEntity;
use App\Catalog\Infrastructure\Doctrine\Entity\TvSeasonEntity;
use App\Catalog\Infrastructure\Doctrine\Entity\TvSeriesEntity;
use App\Catalog\Infrastructure\Doctrine\Entity\VideoEntity;
use App\Catalog\Infrastructure\Doctrine\Entity\VideoPlacementEntity;
use App\Catalog\Infrastructure\Doctrine\Entity\VideoPlacementEpisodeEntity;
use App\Catalog\Application\Port\WatchableTitlePortInterface;
use App\Library\Application\Port\LibraryAccessPortInterface;
use App\Library\Infrastructure\Doctrine\Entity\LibraryEntity;
use App\Library\Infrastructure\Doctrine\Entity\LibraryFileIndexEntity;
use App\Party\Application\Command\CreatePartySessionCommand;
use App\Party\Application\DTO\PartyMediaReference;
use App\Party\Application\DTO\PartyMediaType;
use App\Party\Application\Port\WatchMembershipPortInterface;
use App\Party\Domain\ValueObject\PartyKind;
use App\Shared\Application\Port\SystemSettingsPortInterface;
use App\Shared\Application\Port\TransactionPortInterface;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Tests\Functional\TestCase;
use DateTimeImmutable;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Clock\MockClock;
use App\Activity\Application\Port\SeriesViewingProgressPortInterface;
use App\Session\Application\Port\PlaybackViewingAuthorityInterface;

final class WatchedControllerTest extends TestCase
{
    private string $rootPath;

    protected function setUp(): void
    {
        parent::setUp();
        $this->rootPath = sys_get_temp_dir() . '/baander-watched-' . bin2hex(random_bytes(8));
        (new Filesystem())->mkdir($this->rootPath);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->rootPath);
        parent::tearDown();
    }

    public function testClockHandoffAndManualMarkKeepEffectiveObservationOrdering(): void
    {
        $start = new DateTimeImmutable('2026-11-28T12:00:00.123456+00:00');
        $clock = new MockClock($start);
        $this->useViewingClock($clock);
        $member = $this->createTestUser();
        [$library, $video, $placement, $episodes] = $this->catalog();
        $this->grant($member, $library);
        $report = function (float $position, DateTimeImmutable $reportedAt, string $action = 'pause') use ($member, $video, $episodes): array {
            return $this->assertJsonResponse($this->authenticatedRequest('POST', '/api/activity/videos/' . $video->getPublicId() . '/progress', $member, [
                'titleKind' => 'episode',
                'titleId' => $episodes[0]->publicId->toString(),
                'positionSeconds' => $position,
                'action' => $action,
                'reportedAt' => $reportedAt->format('Y-m-d\TH:i:s.uP'),
            ]), 200)['data'];
        };

        self::assertSame(['recorded' => true], $report(30.0, $start->modify('+1 day')));
        $this->assertObservationTimes($member, $video, $start, $start);
        self::assertSame(['recorded' => false], $report(100.0, $start->modify('+2 days'), 'end'));
        self::assertSame(0, $this->markCount($member));

        $clock->sleep(10);
        self::assertSame(['recorded' => true], $report(40.0, $clock->now()));
        $handoff = $clock->now();
        $this->assertObservationTimes($member, $video, $handoff, $handoff);

        $clock->sleep(10);
        $this->assertJsonResponse($this->authenticatedRequest('PUT', '/api/activity/watched/episode/' . $episodes[0]->publicId, $member, ['watched' => true]), 200);
        $marked = $clock->now();
        self::assertNull($this->position($member, $video));
        $this->assertObservationTimes($member, $video, $marked, $handoff);

        $clock->sleep(10);
        self::assertSame(['recorded' => false], $report(100.0, $start->modify('+15 seconds'), 'end'));
        self::assertSame(1, $this->markCount($member));
        self::assertNull($this->position($member, $video));
        $this->assertObservationTimes($member, $video, $marked, $handoff);

        $clock->sleep(1);
        self::assertSame(['recorded' => true], $report(50.0, $clock->now()));
        self::assertSame(50.0, $this->position($member, $video));
        self::assertSame(1, $this->markCount($member));
        $this->assertObservationTimes($member, $video, $clock->now(), $clock->now());
    }

    public function testAnOlderOfflineCompletionDoesNotReplaceANewerViewingOrAdvanceUpNext(): void
    {
        $member = $this->createTestUser();
        [$library, $video, , $episodes] = $this->catalog();
        $this->grant($member, $library);
        $uri = '/api/activity/videos/' . $video->getPublicId()->toString() . '/progress';
        $titleId = $episodes[0]->publicId->toString();
        $online = new DateTimeImmutable('-2 days');
        $offline = $online->modify('-1 day');
        $report = fn (float $position, string $action, DateTimeImmutable $at): array => $this->assertJsonResponse(
            $this->authenticatedRequest('POST', $uri, $member, [
                'titleKind' => 'episode',
                'titleId' => $titleId,
                'positionSeconds' => $position,
                'action' => $action,
                'reportedAt' => $at->format('Y-m-d\TH:i:s.uP'),
            ]),
            200,
        )['data'];
        $completedEpisode = fn (): ?string => $this->entityManager->getConnection()->fetchOne(
            'SELECT completed_episode_id FROM series_viewing_progress WHERE user_id = :user',
            ['user' => $member->getId()->toString()],
        ) |> (static fn (mixed $value): ?string => is_string($value) ? $value : null);

        self::assertSame(['recorded' => true], $report(12.0, 'pause', $online));
        self::assertSame(['recorded' => false], $report(100.0, 'end', $offline));
        self::assertSame(12.0, $this->position($member, $video));
        self::assertSame(0, $this->markCount($member));
        self::assertNull($completedEpisode(), 'an offline completion older than the server viewing does not advance Up Next');

        self::assertSame(['recorded' => true], $report(100.0, 'end', $online->modify('+1 hour')));
        self::assertNull($this->position($member, $video));
        self::assertSame(2, $this->markCount($member));
        self::assertContains($completedEpisode(), array_map(static fn (TvEpisodeEntity $episode): string => $episode->id->toString(), $episodes));
    }

    public function testOperatorCanChangeClockToleranceWithoutWeakeningWatchedActions(): void
    {
        $latest = new DateTimeImmutable('2026-11-28T12:00:00.123456+00:00');
        $clock = new MockClock($latest);
        $this->useViewingClock($clock);
        $member = $this->createTestUser();
        $operator = $this->createSuperAdminUser();
        [$library, $video, , $episodes] = $this->catalog();
        $this->grant($member, $library);
        $uri = '/api/activity/videos/' . $video->getPublicId() . '/progress';
        $title = $episodes[0]->publicId->toString();
        $report = function (float $position, DateTimeImmutable $time, string $action = 'pause', ?int $requestedTolerance = null) use ($member, $uri, $title): bool {
            $body = [
                'titleKind' => 'episode',
                'titleId' => $title,
                'positionSeconds' => $position,
                'action' => $action,
                'reportedAt' => $time->format('Y-m-d\TH:i:s.uP'),
            ];
            if ($requestedTolerance !== null) {
                $body['clockSkewSeconds'] = $requestedTolerance;
            }

            return $this->assertJsonResponse($this->authenticatedRequest('POST', $uri, $member, $body), 200)['data']['recorded'];
        };
        $key = ActivitySettingDefinitions::PROGRESS_CLOCK_SKEW_SECONDS;
        $definition = $this->assertJsonResponse($this->authenticatedRequest('GET', '/api/admin/settings/definitions', $operator), 200)['data'];
        $definition = array_column($definition, null, 'key')[$key];
        self::assertSame('integer', $definition['type']);
        self::assertSame('system', $definition['scope']);
        self::assertSame(0, $definition['default']);
        self::assertSame(0, $definition['min']);
        self::assertSame('ROLE_SUPER_ADMIN', $definition['editRole']);
        $application = new Application($this->client->getKernel());
        $definitions = new CommandTester($application->find('app:settings:definitions'));
        self::assertSame(Command::SUCCESS, $definitions->execute(['--scope' => 'system', '--json' => true]));
        $consoleDefinitions = json_decode($definitions->getDisplay(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame($definition, array_column($consoleDefinitions, null, 'key')[$key]);

        self::assertTrue($report(40.0, $latest->modify('+1 day')));
        $this->assertObservationTimes($member, $video, $latest, $latest);
        $boundary = $latest->modify('-5 seconds');
        self::assertFalse($report(50.0, $boundary, requestedTolerance: 5));
        self::assertSame(40.0, $this->position($member, $video));

        $patch = ['settings' => [$key => 5]];
        $this->assertJsonResponse($this->authenticatedRequest('PATCH', '/api/admin/settings', $member, $patch), 403);
        $this->assertJsonResponse($this->authenticatedRequest('PATCH', '/api/admin/settings', $operator, ['settings' => [$key => -1]]), 422);
        $settings = $this->assertJsonResponse($this->authenticatedRequest('PATCH', '/api/admin/settings', $operator, $patch), 200)['data'];
        self::assertSame(5, array_column($settings, 'value', 'key')[$key]);
        self::assertFalse($report(50.0, $latest));
        self::assertFalse($report(50.0, $boundary->modify('-1 microsecond')));
        self::assertFalse($report(50.0, $boundary, 'progress'));
        self::assertFalse($report(100.0, $boundary->modify('-1 microsecond'), 'end'));
        self::assertSame(0, $this->markCount($member));
        self::assertTrue($report(50.0, $boundary));
        self::assertSame(50.0, $this->position($member, $video));
        $this->assertObservationTimes($member, $video, $latest, $latest);

        self::assertTrue($report(100.0, $boundary->modify('+1 microsecond'), 'end'));
        self::assertSame(2, $this->markCount($member));
        self::assertFalse($report(60.0, $latest->modify('-1 microsecond')));
        self::assertNull($this->position($member, $video));
        $this->assertObservationTimes($member, $video, $latest, $latest);

        $clock->sleep(1);
        $markedAt = $clock->now();
        $this->assertJsonResponse($this->authenticatedRequest('PUT', '/api/activity/watched/episode/' . $title, $member, ['watched' => false]), 200);
        $beforeMark = $markedAt->modify('-1 microsecond');
        self::assertFalse($report(60.0, $beforeMark));
        self::assertNull($this->position($member, $video));
        $this->assertObservationTimes($member, $video, $markedAt, $latest);
        $clock->sleep(1);
        $rewatchedAt = $clock->now();
        self::assertTrue($report(60.0, $rewatchedAt));
        self::assertFalse($report(70.0, $beforeMark));
        self::assertSame(1, $this->markCount($member));

        $settingsCommand = new CommandTester($application->find('app:settings:set'));
        self::assertSame(Command::SUCCESS, $settingsCommand->execute(['key' => $key, 'value' => '0']));
        $settings = $this->assertJsonResponse($this->authenticatedRequest('GET', '/api/admin/settings', $operator), 200)['data'];
        self::assertSame(0, array_column($settings, 'value', 'key')[$key]);
        self::assertFalse($report(70.0, $rewatchedAt->modify('-1 microsecond')));
        self::assertSame(60.0, $this->position($member, $video));
        $this->assertObservationTimes($member, $video, $rewatchedAt, $rewatchedAt);
    }

    private function useViewingClock(MockClock $clock): void
    {
        $container = static::getContainer();
        $titles = $container->get(WatchableTitlePortInterface::class);
        $positions = $container->get(ResumePositionRepositoryInterface::class);
        $marks = $container->get(WatchedMarkRepositoryInterface::class);
        $transaction = $container->get(TransactionPortInterface::class);
        $members = $container->get(ViewingMemberLockInterface::class);
        $container->set(RecordVideoProgressHandler::class, new RecordVideoProgressHandler(
            $members,
            $titles,
            $container->get(WatchMembershipPortInterface::class),
            $positions,
            $marks,
            $transaction,
            $clock,
            $container->get(SystemSettingsPortInterface::class),
            $container->get(SeriesViewingProgressPortInterface::class),
            $container->get(PlaybackViewingAuthorityInterface::class),
        ));
        $container->set(SetWatchedHandler::class, new SetWatchedHandler($members, $titles, $positions, $marks, $transaction, $clock));
    }

    private function assertObservationTimes(User $member, VideoEntity $video, DateTimeImmutable $reportedAt, DateTimeImmutable $lastPlayedAt): void
    {
        $row = $this->entityManager->getConnection()->fetchAssociative(
            'SELECT reported_at, last_played_at FROM resume_positions WHERE user_id = :user AND video_id = :video',
            ['user' => $member->getId()->toString(), 'video' => $video->getId()->toString()],
        );
        self::assertIsArray($row);
        self::assertEquals($reportedAt, new DateTimeImmutable($row['reported_at']));
        self::assertEquals($lastPlayedAt, new DateTimeImmutable($row['last_played_at']));
        $state = static::getContainer()->get(ViewingStatePortInterface::class)->forMember($member->getId(), videoIds: [$video->getId()]);
        self::assertEquals($lastPlayedAt, $state->resumes[$video->getId()->toString()]->lastPlayedAt);
    }

    public function testSpanCompletionRewatchAndManualUnmarkStayMemberSpecific(): void
    {
        $member = $this->createTestUser();
        $other = $this->createTestUser();
        [$library, $video, $placement, $episodes] = $this->catalog();
        $this->grant($member, $library);
        $this->grant($other, $library);
        $titleId = $episodes[0]->publicId->toString();
        self::assertSame(['recorded' => true], $this->report($member, $video, $titleId, 90.0, 0)['data']);
        self::assertSame(0, $this->markCount($member));
        self::assertSame(90.0, $this->position($member, $video));
        $this->report($member, $video, $titleId, 90.001, 1);
        self::assertSame(2, $this->markCount($member));
        self::assertNull($this->position($member, $video));
        self::assertSame(['recorded' => false], $this->report($member, $video, $titleId, 100.0, 0)['data']);
        $this->report($member, $video, $titleId, 40.0, 2, 'pause');
        self::assertSame(40.0, $this->position($member, $video));
        self::assertSame(2, $this->markCount($member));
        $this->report($other, $video, $titleId, 100.0, 0);
        $response = $this->authenticatedRequest('PUT', '/api/activity/watched/episode/' . $episodes[1]->publicId, $member, ['watched' => false]);
        self::assertSame(['watched' => false, 'titles' => 1], $this->assertJsonResponse($response, 200)['data']);
        self::assertSame(1, $this->markCount($member));
        self::assertSame(2, $this->markCount($other));
        self::assertNull($this->position($member, $video));
        self::assertSame(['recorded' => false], $this->report($member, $video, $titleId, 70.0, 3, 'pause')['data']);
        self::assertNull($this->position($member, $video));
    }

    public function testFileVersionsKeepSeparatePositionsAndAnUpgradeKeepsWatchedMarks(): void
    {
        $member = $this->createTestUser();
        [$library, $oldVideo, $oldPlacement, $episodes, $season, $series] = $this->catalog();
        $this->grant($member, $library);
        [$replacement] = $this->file($library, $series, array_slice($episodes, 0, 2), 'replacement.mp4');
        $this->entityManager->flush();
        $title = $episodes[0]->publicId->toString();
        $this->report($member, $oldVideo, $title, 30.0, 0);
        self::assertSame(30.0, $this->position($member, $oldVideo));
        self::assertNull($this->position($member, $replacement));
        $this->report($member, $replacement, $title, 50.0, 1);
        self::assertSame(30.0, $this->position($member, $oldVideo));
        self::assertSame(50.0, $this->position($member, $replacement));
        $this->report($member, $oldVideo, $title, 100.0, 2);
        self::assertSame(2, $this->markCount($member));
        self::assertSame(50.0, $this->position($member, $replacement));
        $this->entityManager->remove($oldPlacement);
        $this->entityManager->flush();
        [$upgrade] = $this->file($library, $series, array_slice($episodes, 0, 2), 'upgrade.mp4');
        $this->entityManager->flush();
        self::assertSame(2, $this->markCount($member));
        self::assertNull($this->position($member, $upgrade));
    }

    public function testManualSeasonMarkIncludesOnlyOwnedAvailableEpisodesAndDoesNotMarkFutureOnes(): void
    {
        $member = $this->createTestUser();
        [$library, $video, $placement, $episodes, $season, $series] = $this->catalog();
        $this->grant($member, $library);
        $response = $this->authenticatedRequest('PUT', '/api/activity/watched/season/' . $season->publicId, $member, ['watched' => true]);
        self::assertSame(['watched' => true, 'titles' => 8], $this->assertJsonResponse($response, 200)['data']);
        self::assertSame(8, $this->markCount($member));
        $new = TvEpisode::create($series->id, $season->id, 11, 'New arrival');
        $this->entityManager->persist(new TvEpisodeEntity($series, $season, $new->getState()));
        $this->entityManager->flush();
        self::assertSame(0, (int) $this->entityManager->getConnection()->fetchOne(
            'SELECT count(*) FROM watched_marks WHERE user_id = :user AND episode_id = :episode',
            ['user' => $member->getId()->toString(), 'episode' => $new->getId()->toString()],
        ));
    }

    public function testExtrasResumeThroughPauseAndFinishWithoutWatchedMarks(): void
    {
        $member = $this->createTestUser();
        [$library, $video, $placement] = $this->catalog(extra: true);
        $this->grant($member, $library);
        $title = $placement->publicId->toString();
        $this->report($member, $video, $title, 30.0, 0, kind: 'extra');
        self::assertSame(30.0, $this->position($member, $video));
        $this->report($member, $video, $title, 40.0, 1, 'pause', 'extra');
        self::assertSame(40.0, $this->position($member, $video));
        $this->report($member, $video, $title, 80.0, 2, kind: 'extra');
        self::assertSame(80.0, $this->position($member, $video));
        $this->report($member, $video, $title, 100.0, 3, 'end', 'extra');
        self::assertNull($this->position($member, $video));
        self::assertSame(0, $this->markCount($member));
    }

    public function testPartyReportsAreIgnoredWhileManualMarksRemainExplicit(): void
    {
        $member = $this->createTestUser();
        [$library, $video, $placement, $episodes] = $this->catalog();
        $this->grant($member, $library);
        // The member hosts a watch party whose current item is the video.
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new CreatePartySessionCommand(
            $member->getId(),
            PartyKind::WatchParty,
            new PartyMediaReference(PartyMediaType::Video, $video->getPublicId()),
        ));
        self::assertSame(['recorded' => false], $this->report($member, $video, $episodes[0]->publicId->toString(), 100.0, 0)['data']);
        self::assertNull($this->position($member, $video));
        self::assertSame(0, $this->markCount($member));
        $response = $this->authenticatedRequest('PUT', '/api/activity/watched/episode/' . $episodes[0]->publicId, $member, ['watched' => true]);
        $this->assertJsonResponse($response, 200);
        self::assertSame(1, $this->markCount($member));
    }

    public function testAuthenticationScopeAndProgressInputAreValidated(): void
    {
        $member = $this->createTestUser();
        [$library, $video, $placement, $episodes] = $this->catalog();
        $uri = '/api/activity/videos/' . $video->getPublicId() . '/progress';
        $body = ['titleKind' => 'episode', 'titleId' => $episodes[0]->publicId->toString(), 'positionSeconds' => 40.0, 'action' => 'pause', 'reportedAt' => '2020-01-01T00:00:00Z'];
        $this->assertJsonResponse($this->anonymousRequest('POST', $uri, $body), 401);
        $this->assertJsonResponse($this->authenticatedRequest('POST', $uri, $member, $body), 404);
        $this->assertJsonResponse($this->authenticatedRequest('PUT', '/api/activity/watched/episode/' . $episodes[0]->publicId, $member, ['watched' => true]), 404);
        $this->grant($member, $library);
        foreach ([['positionSeconds' => -1], ['action' => 'unknown'], ['reportedAt' => '2026-02-30T00:00:00Z'], ['reportedAt' => '2026-01-01T00:00:00'], ['titleKind' => 'season']] as $invalid) {
            $invalidBody = array_replace($body, $invalid);
            $this->assertJsonResponse($this->authenticatedRequest('POST', $uri, $member, $invalidBody), 422);
        }
        $missingBody = array_replace($body, ['titleId' => (new PublicId())->toString()]);
        $this->assertJsonResponse($this->authenticatedRequest('POST', $uri, $member, $missingBody), 404);
        self::assertSame(0, $this->markCount($member));
        self::assertNull($this->position($member, $video));
    }

    /** The series has no known credits, so a member who sees it is refused without a change. */
    public function testCreditsReportIsAuthenticatedValidatedAndRefusedWithoutKnownCredits(): void
    {
        $member = $this->createTestUser();
        [$library, $video, , $episodes] = $this->catalog();
        $uri = '/api/activity/videos/' . $video->getPublicId() . '/credits';
        $body = ['episodeId' => $episodes[0]->publicId->toString(), 'positionSeconds' => 95.0, 'reportedAt' => '2020-01-01T00:00:00Z'];

        $this->assertJsonResponse($this->anonymousRequest('POST', $uri, $body), 401);
        $this->assertJsonResponse($this->authenticatedRequest('POST', $uri, $member, $body), 404);
        $this->grant($member, $library);
        foreach ([['positionSeconds' => -1], ['episodeId' => 'not-a-public-id'], ['reportedAt' => '2026-01-01T00:00:00']] as $invalid) {
            $invalidBody = array_replace($body, $invalid);
            $this->assertJsonResponse($this->authenticatedRequest('POST', $uri, $member, $invalidBody), 422);
        }
        $this->assertJsonResponse($this->authenticatedRequest('POST', $uri, $member, $body), 409);

        self::assertSame(0, $this->markCount($member));
        self::assertNull($this->position($member, $video));
    }

    /** @return array{LibraryEntity, VideoEntity, VideoPlacementEntity, list<TvEpisodeEntity>, TvSeasonEntity, TvSeriesEntity} */
    private function catalog(bool $extra = false): array
    {
        $library = new LibraryEntity('Watched test', 'watched-' . bin2hex(random_bytes(8)), $this->rootPath, 'tv_show', 'local');
        $seriesModel = TvSeries::create($library->getId(), 'Show', 'Show');
        $series = new TvSeriesEntity($library, $seriesModel->getState());
        $seasonModel = TvSeason::create($series->id, 1);
        $season = new TvSeasonEntity($series, $seasonModel->getState());
        foreach ([$library, $series, $season] as $entity) {
            $this->entityManager->persist($entity);
        }
        $episodes = [];
        for ($number = 1; $number <= 10; ++$number) {
            $episode = TvEpisode::create($series->id, $season->id, $number, 'Episode ' . $number);
            $episodes[] = $entity = new TvEpisodeEntity($series, $season, $episode->getState());
            $this->entityManager->persist($entity);
        }
        [$video, $placement] = $this->file($library, $series, $extra ? [] : array_slice($episodes, 0, 2), 'span.mp4');
        if (!$extra) {
            foreach (array_slice($episodes, 2, 6) as $episode) {
                $this->file($library, $series, [$episode], 'episode-' . $episode->episodeNumber . '.mp4');
            }
        }
        $this->entityManager->flush();

        return [$library, $video, $placement, $episodes, $season, $series];
    }

    /**
     * @param list<TvEpisodeEntity> $episodes
     * @return array{VideoEntity, VideoPlacementEntity}
     */
    private function file(LibraryEntity $library, TvSeriesEntity $series, array $episodes, string $relativePath): array
    {
        $path = $this->rootPath . '/' . $relativePath;
        $contents = random_bytes(32) |> bin2hex(...);
        file_put_contents($path, $contents);
        $hash = hash_file('xxh3', $path);
        self::assertIsString($hash);
        $video = new VideoEntity(new PublicId(), $path, $hash);
        $video->setDuration(100);
        $placement = VideoPlacement::create($library->getId(), $video->getId(), $relativePath, [], seriesId: $series->id);
        if ($episodes === []) {
            $placement->assignExtra(ExtraKind::Trailer);
        } else {
            $placement->assignEpisodes(array_map(static fn (TvEpisodeEntity $episode): Uuid => $episode->id, $episodes));
        }
        $entity = new VideoPlacementEntity($library, $video, $placement->getState());
        $entity->series = $series;
        foreach ($episodes as $ordinal => $episode) {
            $entity->episodes->add(new VideoPlacementEpisodeEntity($entity, $episode, $ordinal));
        }
        $index = new LibraryFileIndexEntity(Uuid::v7(), $library->getId(), $path, $hash, (int) filesize($path), 'mp4', (int) filemtime($path), new DateTimeImmutable());
        foreach ([$video, $entity, $index] as $persisted) {
            $this->entityManager->persist($persisted);
        }

        return [$video, $entity];
    }

    private function grant(User $user, LibraryEntity $library): void
    {
        static::getContainer()->get(LibraryAccessPortInterface::class)->grant($user->getId(), $library->getId());
    }

    /** @return array<array-key, mixed> */
    private function report(User $user, VideoEntity $video, string $titleId, float $position, int $second, string $action = 'progress', string $kind = 'episode'): array
    {
        return $this->assertJsonResponse($this->authenticatedRequest('POST', '/api/activity/videos/' . $video->getPublicId() . '/progress', $user, [
            'titleKind' => $kind,
            'titleId' => $titleId,
            'positionSeconds' => $position,
            'action' => $action,
            'reportedAt' => sprintf('2020-01-01T00:00:%02dZ', $second),
        ]), 200);
    }

    private function markCount(User $member): int
    {
        return (int) $this->entityManager->getConnection()->fetchOne('SELECT count(*) FROM watched_marks WHERE user_id = :user', ['user' => $member->getId()->toString()]);
    }

    private function position(User $member, VideoEntity $video): ?float
    {
        $value = $this->entityManager->getConnection()->fetchOne('SELECT position_seconds FROM resume_positions WHERE user_id = :user AND video_id = :video', ['user' => $member->getId()->toString(), 'video' => $video->getId()->toString()]);

        return $value === false || $value === null ? null : (float) $value;
    }
}
