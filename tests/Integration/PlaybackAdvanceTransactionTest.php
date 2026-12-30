<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Tests\Fixtures\Activity\PresentMembers;
use App\Activity\Application\Command\RecordVideoProgressCommand;
use App\Activity\Application\Command\VideoProgressAction;
use App\Activity\Application\CommandHandler\RecordVideoProgressHandler;
use App\Activity\Infrastructure\Doctrine\EpisodeAdvanceProgress;
use App\Activity\Infrastructure\Doctrine\Repository\ResumePositionRepository;
use App\Activity\Infrastructure\Doctrine\Repository\WatchedMarkRepository;
use App\Activity\Infrastructure\Doctrine\SeriesViewingProgress;
use App\Catalog\Application\Port\MemberViewingReadInterface;
use App\Catalog\Application\Port\VideoAvailabilityPortInterface;
use App\Catalog\Domain\Model\TvEpisode;
use App\Catalog\Domain\Model\TvSeason;
use App\Catalog\Domain\Model\TvSeries;
use App\Catalog\Domain\Model\VideoPlacement;
use App\Catalog\Domain\ReadModel\VideoPlacementPath;
use App\Catalog\Infrastructure\Doctrine\Entity\VideoEntity;
use App\Catalog\Infrastructure\Doctrine\Repository\TvCatalogRepository;
use App\Catalog\Infrastructure\Doctrine\WatchableTitleLookup;
use App\Library\Application\Port\LibraryReadScopeProviderInterface;
use App\Library\Infrastructure\Doctrine\Entity\LibraryEntity;
use App\Media\Application\Port\PlaybackMediaAccessInterface;
use App\Party\Application\Port\WatchMembershipPortInterface;
use App\Session\Application\Port\PlaybackOperation;
use App\Session\Application\Service\EpisodeAdvance;
use App\Session\Application\Service\PlaybackCoordinator;
use App\Session\Infrastructure\Doctrine\PlaybackStore;
use App\Session\Infrastructure\Doctrine\PlaybackViewingStore;
use App\Shared\Application\Exception\ConflictException;
use App\Shared\Application\Port\SystemSettingsPortInterface;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use App\Shared\Infrastructure\Doctrine\DoctrineTransaction;
use App\Tests\Fixtures\Session\PlaybackPersistenceScenarios;
use App\UserPreference\Application\Port\UserSettingsContractInterface;
use App\UserPreference\Application\Port\UserSettingView;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\TestCase;
use SwooleBundle\SwooleBundle\Bridge\Swoole\Swoole;
use Symfony\Component\Clock\MockClock;
use App\Activity\Domain\Model\ViewingOrigin;

final class PlaybackAdvanceTransactionTest extends TestCase
{
    use PlaybackPersistenceScenarios;

    public function testFailureAfterActivityWritesRollsBackBothContextsAndReplayAppliesOnce(): void
    {
        [$owner, $video, $first, $second, $service, $progress] = $this->fixture();
        $runner = $this->endpoint($service, $owner, ['capabilities' => ['video']]);
        $initial = $this->load($service, $owner, $runner, $video, $first);
        $sourceGeneration = $initial['viewing']['generation'];
        $request = $this->advanceRequest($initial, $runner, $video, $second);
        $queued = $service->execute($owner, PlaybackOperation::Advance, $request, $runner['capability']);
        $command = $this->pending($service, $owner, $runner)['commands'][0];
        try {
            $service->execute($owner, PlaybackOperation::Transfer, [
                'requestId' => new Uuid()->toString(), 'expectedRevision' => $queued['revision'],
                'targetIncarnationId' => $runner['incarnationId'],
            ]);
            self::fail('Transfer must wait for the advancing runner acknowledgement.');
        } catch (ConflictException $error) {
            self::assertStringContainsString('has not answered the last request', $error->getMessage());
        }
        $connection = $this->manager->getConnection();
        $connection->executeStatement(<<<'SQL'
            CREATE FUNCTION fail_advance_ack() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                IF NOT EXISTS (SELECT 1 FROM watched_marks WHERE user_id = NEW.user_id) THEN
                    RAISE EXCEPTION 'Activity did not run before acknowledgement';
                END IF;
                RAISE EXCEPTION 'Injected acknowledgement persistence failure';
            END $$
            SQL);
        $connection->executeStatement(<<<'SQL'
            CREATE TRIGGER fail_advance_ack BEFORE UPDATE ON playback_commands
            FOR EACH ROW WHEN (NEW.type = 'advance' AND NEW.acknowledged_at IS NOT NULL)
            EXECUTE FUNCTION fail_advance_ack()
            SQL);
        try {
            $this->ack($service, $owner, $runner, $command, 'applied', 450.0);
            self::fail('The injected command write must fail.');
        } catch (DriverException $error) {
            self::assertStringContainsString('Injected acknowledgement persistence failure', $error->getMessage());
        }
        self::assertSame(0, (int) $this->observer->fetchOne('SELECT count(*) FROM watched_marks WHERE user_id = ?', [$owner->toString()]));
        self::assertSame(0, (int) $this->observer->fetchOne('SELECT count(*) FROM series_viewing_progress WHERE user_id = ?', [$owner->toString()]));
        self::assertNull($this->observer->fetchOne('SELECT acknowledged_at FROM playback_commands WHERE id = ?', [$command['id']]));
        $rolledBack = $service->execute($owner, PlaybackOperation::Snapshot, []);
        self::assertSame($sourceGeneration, $rolledBack['viewing']['generation']);
        self::assertSame($first->getPublicId()->toString(), $rolledBack['media']['viewing']['titleId']);
        self::assertSame($queued['revision'], $rolledBack['revision']);
        self::assertSame(440.0, (float) $this->observer->fetchOne('SELECT position_seconds FROM resume_positions WHERE user_id = ?', [$owner->toString()]));
        $connection->executeStatement('DROP TRIGGER fail_advance_ack ON playback_commands');
        $applied = $this->ack($service, $owner, $runner, $command, 'applied', 450.0);
        $replayed = $this->ack($service, $owner, $runner, $command, 'applied', 450.0);
        self::assertSame($applied['viewing'], $replayed['viewing']);
        self::assertSame($applied['revision'], $replayed['revision']);
        $lateCancel = $request;
        $lateCancel['requestId'] = new Uuid()->toString();
        $lateCancel['action'] = 'cancel';
        try {
            $service->execute($owner, PlaybackOperation::Advance, $lateCancel, $runner['capability']);
            self::fail('A cancellation of the completed source cannot cancel the successor.');
        } catch (ConflictException $error) {
            self::assertStringContainsString('viewing has changed', $error->getMessage());
        }
        self::assertFalse($service->execute($owner, PlaybackOperation::Snapshot, [])['viewing']['cancelled']);
        self::assertSame($second->getPublicId()->toString(), $applied['media']['viewing']['titleId']);
        self::assertSame([$first->getId()->toString()], $this->observer->fetchFirstColumn('SELECT episode_id FROM watched_marks WHERE user_id = ?', [$owner->toString()]));
        self::assertSame($second->getId()->toString(), $this->observer->fetchOne('SELECT origin_episode_id FROM resume_positions WHERE user_id = ?', [$owner->toString()]));
        self::assertSame(450.0, (float) $this->observer->fetchOne('SELECT position_seconds FROM resume_positions WHERE user_id = ?', [$owner->toString()]));
        self::assertFalse($progress(new RecordVideoProgressCommand(
            $owner, $video->getPublicId(), 'episode', $first->getPublicId(), 460.0,
            VideoProgressAction::Progress, new \DateTimeImmutable('+2 seconds'), $sourceGeneration,
        ))->recorded);
        self::assertSame(450.0, (float) $this->observer->fetchOne('SELECT position_seconds FROM resume_positions WHERE user_id = ?', [$owner->toString()]));
    }

    public function testTransferredSourceAndCancelledViewingCannotAdvance(): void
    {
        [$owner, $video, $first, $second, $service] = $this->fixture();
        $source = $this->endpoint($service, $owner, ['capabilities' => ['video']]);
        $loaded = $this->load($service, $owner, $source, $video, $first);
        $target = $this->endpoint($service, $owner, ['capabilities' => ['video']]);
        $transferring = $service->execute($owner, PlaybackOperation::Transfer, [
            'requestId' => new Uuid()->toString(), 'expectedRevision' => $loaded['revision'],
            'targetIncarnationId' => $target['incarnationId'],
        ]);
        try {
            $service->execute($owner, PlaybackOperation::Advance, $this->advanceRequest($transferring, $source, $video, $second), $source['capability']);
            self::fail('An admitted transfer fences the expired countdown.');
        } catch (ConflictException $error) {
            self::assertStringContainsString('waits for playback reconciliation', $error->getMessage());
        }
        $this->answer($service, $owner, $target, 'prepared');
        $this->answer($service, $owner, $source, 'quiesced', 440.0);
        $transferred = $this->answer($service, $owner, $target, 'started', 440.0);
        try {
            $service->execute($owner, PlaybackOperation::Advance, $this->advanceRequest($transferred, $source, $video, $second), $source['capability']);
            self::fail('The source lost its execution authority.');
        } catch (ConflictException $error) {
            self::assertStringContainsString('Only the active runner', $error->getMessage());
        }
        $cancel = $this->advanceRequest($loaded, $source, $video, $second);
        $cancel['action'] = 'cancel';
        $cancelled = $service->execute($owner, PlaybackOperation::Advance, $cancel, $source['capability']);
        self::assertTrue($cancelled['viewing']['cancelled']);
        self::assertSame($loaded['viewing']['generation'], $cancelled['viewing']['generation']);
        try {
            $service->execute($owner, PlaybackOperation::Advance, $this->advanceRequest($cancelled, $target, $video, $second), $target['capability']);
            self::fail('Cancelled viewing cannot advance.');
        } catch (ConflictException $error) {
            self::assertStringContainsString('disabled for this viewing', $error->getMessage());
        }
        self::assertSame(0, (int) $this->observer->fetchOne("SELECT count(*) FROM playback_commands WHERE type = 'advance'"));
    }

    public function testCancelSurvivesAnUnrelatedPendingCommandAndItsAcknowledgement(): void
    {
        [$owner, $video, $first, $second, $service] = $this->fixture();
        $runner = $this->endpoint($service, $owner, ['capabilities' => ['video']]);
        $loaded = $this->load($service, $owner, $runner, $video, $first);
        $pause = $service->execute($owner, PlaybackOperation::Control, [
            'requestId' => new Uuid()->toString(), 'expectedRevision' => $loaded['revision'],
            'incarnationId' => $runner['incarnationId'], 'action' => 'pause',
        ], $runner['capability']);
        $cancel = $this->advanceRequest($loaded, $runner, $video, $second);
        $cancel['action'] = 'cancel';
        $cancelled = $service->execute($owner, PlaybackOperation::Advance, $cancel, $runner['capability']);
        self::assertTrue($cancelled['viewing']['cancelled']);
        self::assertSame($pause['revision'], $cancelled['revision']);
        $settled = $this->answer($service, $owner, $runner, 'paused', 440.0);
        self::assertTrue($settled['viewing']['cancelled']);
        self::assertSame('paused', $settled['observedState']);
        $replayed = $service->execute($owner, PlaybackOperation::Advance, $cancel, $runner['capability']);
        self::assertTrue($replayed['viewing']['cancelled']);
        self::assertSame($settled['revision'], $replayed['revision']);
    }

    public function testExpiredAdvanceCanBeCancelledWithoutCompletingItsSource(): void
    {
        [$owner, $video, $first, $second, $service] = $this->fixture();
        $runner = $this->endpoint($service, $owner, ['capabilities' => ['video']]);
        $loaded = $this->load($service, $owner, $runner, $video, $first);
        $service->execute($owner, PlaybackOperation::Advance, $this->advanceRequest($loaded, $runner, $video, $second), $runner['capability']);
        $this->expireCommands($owner);
        $expired = $service->execute($owner, PlaybackOperation::Snapshot, []);
        $cancel = $this->advanceRequest($loaded, $runner, $video, $second);
        $cancel['action'] = 'cancel';
        $cancelled = $service->execute($owner, PlaybackOperation::Advance, $cancel, $runner['capability']);
        self::assertTrue($cancelled['viewing']['cancelled']);
        self::assertSame($expired['viewing']['generation'], $cancelled['viewing']['generation']);
        self::assertSame(0, (int) $this->observer->fetchOne('SELECT count(*) FROM watched_marks WHERE user_id = ?', [$owner->toString()]));
    }

    /** @return array{Uuid,VideoEntity,TvEpisode,TvEpisode,PlaybackCoordinator,RecordVideoProgressHandler} */
    private function fixture(): array
    {
        $owner = $this->createUser();
        $library = new LibraryEntity('Autoplay', 'autoplay', '/media/baander.app/autoplay', 'tv_show', 'local');
        $video = new VideoEntity(new PublicId(), '/media/baander.app/autoplay/double.mkv', 'autoplay-source');
        $video->setDuration(1000);
        $this->manager->persist($library);
        $this->manager->persist($video);
        $this->manager->flush();
        $catalog = new TvCatalogRepository($this->manager);
        $series = TvSeries::create($library->getId(), '/media/baander.app/autoplay', 'Autoplay series');
        $catalog->saveSeries($series);
        $catalog->flush();
        $season = TvSeason::create($series->getId(), 1);
        $catalog->saveSeason($season);
        $catalog->flush();
        $first = TvEpisode::create($series->getId(), $season->getId(), 1, 'First');
        $second = TvEpisode::create($series->getId(), $season->getId(), 2, 'Second');
        $catalog->saveEpisode($first);
        $catalog->saveEpisode($second);
        $catalog->flush();
        $placement = VideoPlacement::create($library->getId(), $video->getId(), 'double.mkv', [], seriesId: $series->getId());
        $placement->assignEpisodes([$first->getId(), $second->getId()]);
        $catalog->savePlacement($placement);
        $catalog->flush();
        $scope = $this->createStub(LibraryReadScopeProviderInterface::class);
        $scope->method('forUser')->willReturn(LibraryReadScope::restricted([$library->getId()]));
        $availability = $this->createStub(VideoAvailabilityPortInterface::class);
        $availability->method('forVideos')->willReturn([$video->getId()->toString() => true]);
        $availability->method('availablePaths')->willReturn([$video->getId()->toString() => [new VideoPlacementPath($video->getId(), $library->getId(), $video->getPath(), $video->getHash())]]);
        $connection = $this->manager->getConnection();
        $titles = new WatchableTitleLookup($connection, $scope, $availability);
        $positions = new ResumePositionRepository($connection);
        $marks = new WatchedMarkRepository($connection, $this->manager);
        $seriesProgress = new SeriesViewingProgress($connection);
        $parties = $this->createStub(WatchMembershipPortInterface::class);
        $registry = $this->createStub(ManagerRegistry::class);
        $registry->method('getManager')->willReturn($this->manager);
        $transaction = new DoctrineTransaction($registry, new Swoole());
        $settings = $this->createStub(UserSettingsContractInterface::class);
        $settings->method('setting')->willReturn(new UserSettingView('video.autoplay_next_episode', 'Autoplay', 'boolean', [], true, null, true, true, true, 'default'));
        $rows = $this->createStub(MemberViewingReadInterface::class);
        $rows->method('successor')->willReturn([
            'sourceEpisodeId' => $first->getPublicId()->toString(), 'sourceVideoId' => $video->getPublicId()->toString(),
            'fileHash' => 'autoplay-source', 'creditsStartSeconds' => 400.0, 'successorStartSeconds' => 450.0,
            'successor' => ['titleId' => $second->getPublicId()->toString(), 'videoId' => $video->getPublicId()->toString(), 'positionSeconds' => 0.0],
        ]);
        $store = new PlaybackStore($this->manager);
        $advance = new EpisodeAdvance($rows, $scope, $settings, new EpisodeAdvanceProgress($connection, $titles, $positions, $marks, $seriesProgress), $titles, $parties, $store);
        $coordinator = new PlaybackCoordinator($store, $transaction, $this->createStub(PlaybackMediaAccessInterface::class), $advance);
        $system = $this->createStub(SystemSettingsPortInterface::class);
        $system->method('get')->willReturn(0);
        $progress = new RecordVideoProgressHandler(new PresentMembers(), $titles, $parties, $positions, $marks, $transaction, new MockClock('+1 hour'), $system, $seriesProgress, new PlaybackViewingStore($this->manager));
        $transaction->run(fn () => $positions->record($owner, $video->getId(), 440.0, new \DateTimeImmutable('-1 minute'), true, origin: new ViewingOrigin($placement->getId(), $first->getId())));
        return [$owner, $video, $first, $second, $coordinator, $progress];
    }

    /** @param array<string,mixed> $runner
     * @return array<string,mixed>
     */
    private function load(PlaybackCoordinator $service, Uuid $owner, array $runner, VideoEntity $video, TvEpisode $episode): array
    {
        $loaded = $service->execute($owner, PlaybackOperation::Control, [
            'requestId' => new Uuid()->toString(), 'expectedRevision' => 0, 'action' => 'load',
            'media' => ['kind' => 'video', 'publicId' => $video->getPublicId()->toString(), 'viewing' => ['titleKind' => 'episode', 'titleId' => $episode->getPublicId()->toString()]],
            'position' => 440.0, 'desiredState' => 'playing',
        ]);
        $service->execute($owner, PlaybackOperation::Transfer, [
            'requestId' => new Uuid()->toString(), 'expectedRevision' => $loaded['revision'], 'targetIncarnationId' => $runner['incarnationId'],
        ]);
        $this->answer($service, $owner, $runner, 'prepared');
        return $this->answer($service, $owner, $runner, 'started', 440.0);
    }

    /** @param array<string,mixed> $snapshot
     * @param array<string,mixed> $runner
     * @return array<string,mixed>
     */
    private function advanceRequest(array $snapshot, array $runner, VideoEntity $video, TvEpisode $target): array
    {
        return ['requestId' => new Uuid()->toString(), 'expectedRevision' => $snapshot['revision'],
            'incarnationId' => $runner['incarnationId'], 'sourceGeneration' => $snapshot['viewing']['generation'],
            'action' => 'advance', 'targetVideoId' => $video->getPublicId()->toString(), 'targetEpisodeId' => $target->getPublicId()->toString()];
    }
}
