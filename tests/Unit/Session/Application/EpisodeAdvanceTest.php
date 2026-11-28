<?php

declare(strict_types=1);

namespace App\Tests\Unit\Session\Application;

use App\Activity\Application\DTO\EpisodeAdvanceProgress;
use App\Activity\Application\Port\EpisodeAdvanceProgressPortInterface;
use App\Catalog\Application\Port\MemberViewingReadInterface;
use App\Catalog\Application\Dto\WatchableVideo;
use App\Catalog\Application\Port\WatchableTitlePortInterface;
use App\Party\Application\Port\WatchMembershipPortInterface;
use App\Library\Application\Port\LibraryReadScopeProviderInterface;
use App\Media\Application\Port\PlaybackMediaAccessInterface;
use App\Session\Application\Port\PlaybackOperation;
use App\Session\Application\Port\PlaybackStoreInterface;
use App\Session\Application\Service\EpisodeAdvance;
use App\Session\Application\Service\PlaybackCoordinator;
use App\Session\Domain\Model\ListeningSession\ListeningSession;
use App\Session\Domain\Model\Playback\PlaybackMedia;
use App\Session\Domain\Model\Playback\PlaybackState;
use App\Session\Domain\Model\Playback\PlaybackViewingContext;
use App\Shared\Application\Exception\ConflictException;
use App\Shared\Application\Port\TransactionPortInterface;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use App\UserPreference\Application\Port\UserSettingsContractInterface;
use App\UserPreference\Application\Port\UserSettingView;
use PHPUnit\Framework\TestCase;

final class EpisodeAdvanceTest extends TestCase
{
    public function testOnlyAppliedAcknowledgementChangesTheEpisodeAndCompletesTheSource(): void
    {
        $session = $this->session();
        $generation = $session->viewing()['generation'];
        $catalog = $this->createStub(MemberViewingReadInterface::class);
        $target = new PublicId()->toString();
        $catalog->method('successor')->willReturn($this->candidate($session, $target));
        $progress = $this->createMock(EpisodeAdvanceProgressPortInterface::class);
        $progress->expects(self::once())->method('acknowledge')->with(self::callback(
            static fn(EpisodeAdvanceProgress $event): bool => $event->sourceCompletionPositionSeconds === null
                && $event->targetPositionSeconds === 95.0
                && $event->sourceEpisodePublicId->toString() === $session->media()->viewing->titleId->toString(),
        ));
        $advance = $this->advance($catalog, $progress);
        $payload = $advance->prepare($session, [
            'sourceGeneration' => $generation, 'targetEpisodeId' => $target,
            'targetVideoId' => $session->media()->publicId->toString(),
        ]);
        self::assertSame(95.0, $payload['position']);
        self::assertTrue($payload['sameFile']);
        self::assertNotSame($target, $session->media()->viewing->titleId->toString());
        self::assertSame($generation, $session->viewing()['generation']);
        $advance->apply($session, $payload, 95.0);
        self::assertSame($target, $session->media()->viewing->titleId->toString());
        self::assertSame(95.0, $session->getPosition());
        self::assertNotSame($generation, $session->viewing()['generation']);
        self::assertSame($generation, $session->viewing()['previousGeneration']);
    }

    public function testEnqueueDoesNotCompleteAndAcknowledgementReplayCompletesOnce(): void
    {
        $session = $this->session();
        $generation = $session->viewing()['generation'];
        $target = new PublicId()->toString();
        $catalog = $this->createStub(MemberViewingReadInterface::class);
        $catalog->method('successor')->willReturn($this->candidate($session, $target));
        $progress = $this->createMock(EpisodeAdvanceProgressPortInterface::class);
        $progress->expects(self::once())->method('acknowledge');
        $command = null;
        $store = $this->createMock(PlaybackStoreInterface::class);
        $store->method('lockSession')->willReturn($session);
        $store->method('endpoint')->willReturn([
            'id' => $session->activeIncarnationId()->toString(), 'epoch' => 1, 'available' => true,
        ]);
        $store->expects(self::once())->method('insertCommand')->willReturnCallback(static function (array $record) use (&$command): void {
            $command = $record + ['acknowledged_at' => null];
        });
        $store->method('command')->willReturnCallback(static function () use (&$command): array {
            return $command;
        });
        $store->expects(self::once())->method('acknowledgeCommand')->willReturnCallback(static function () use (&$command): void {
            $command['acknowledged_at'] = '2026-11-28T23:30:00Z';
            $command['outcome'] = 'applied';
        });
        $store->method('snapshot')->willReturn([]);
        $transactions = $this->createStub(TransactionPortInterface::class);
        $transactions->method('run')->willReturnCallback(static fn(callable $operation): mixed => $operation());
        $coordinator = new PlaybackCoordinator($store, $transactions, $this->createStub(PlaybackMediaAccessInterface::class), $this->advance($catalog, $progress, store: $store));
        $coordinator->execute($session->getUserId(), PlaybackOperation::Advance, [
            'requestId' => new Uuid()->toString(), 'expectedRevision' => $session->revision(),
            'incarnationId' => $session->activeIncarnationId()->toString(), 'sourceGeneration' => $generation,
            'action' => 'advance', 'targetEpisodeId' => $target, 'targetVideoId' => $session->media()->publicId->toString(),
        ], 'capability');
        self::assertSame($generation, $session->viewing()['generation']);
        self::assertNotSame($target, $session->media()->viewing->titleId->toString());
        $pendingRevision = $session->revision();
        $coordinator->execute($session->getUserId(), PlaybackOperation::Advance, [
            'requestId' => new Uuid()->toString(), 'expectedRevision' => $pendingRevision - 1,
            'incarnationId' => $session->activeIncarnationId()->toString(), 'sourceGeneration' => $generation,
            'action' => 'cancel',
        ], 'capability');
        self::assertTrue($session->viewing()['cancelled']);
        self::assertSame($pendingRevision, $session->revision());
        $acknowledgement = [
            'commandId' => $command['id'], 'attemptId' => $command['attempt_id'],
            'revision' => $command['revision'], 'epoch' => 1, 'incarnationId' => $session->activeIncarnationId()->toString(),
            'outcome' => 'applied', 'position' => 95.0,
        ];
        $coordinator->execute($session->getUserId(), PlaybackOperation::Acknowledge, $acknowledgement, 'capability');
        $coordinator->execute($session->getUserId(), PlaybackOperation::Acknowledge, $acknowledgement, 'capability');
        self::assertSame($target, $session->media()->viewing->titleId->toString());
        self::assertSame($generation, $session->viewing()['previousGeneration']);
    }

    public function testCancellationSurvivesTheSameViewingAndFreshLoadClearsIt(): void
    {
        $session = $this->session();
        $generation = $session->viewing()['generation'];
        $session->cancelAutoplay();
        self::assertTrue($session->viewing()['cancelled']);
        $advance = $this->advance($this->createStub(MemberViewingReadInterface::class), $this->createStub(EpisodeAdvanceProgressPortInterface::class));
        try {
            $advance->prepare($session, ['sourceGeneration' => $generation]);
            self::fail('Cancellation must reject advance.');
        } catch (ConflictException) {
            $session->beginViewing();
        }
        self::assertFalse($session->viewing()['cancelled']);
        self::assertNull($session->viewing()['previousGeneration']);
        self::assertNotSame($generation, $session->viewing()['generation']);
    }

    public function testInactiveEndpointCannotAdvance(): void
    {
        $session = $this->session();
        $endpoint = new Uuid();
        $store = $this->createStub(PlaybackStoreInterface::class);
        $store->method('lockSession')->willReturn($session);
        $store->method('endpoint')->willReturn(['id' => $endpoint->toString(), 'available' => true]);
        $transactions = $this->createStub(TransactionPortInterface::class);
        $transactions->method('run')->willReturnCallback(static fn(callable $operation): mixed => $operation());
        $service = new PlaybackCoordinator($store, $transactions, $this->createStub(PlaybackMediaAccessInterface::class), $this->advance($this->createStub(MemberViewingReadInterface::class), $this->createStub(EpisodeAdvanceProgressPortInterface::class), store: $store));
        $this->expectException(ConflictException::class);
        $this->expectExceptionMessage('Only the active runner');
        $service->execute($session->getUserId(), PlaybackOperation::Advance, [
            'requestId' => new Uuid()->toString(), 'incarnationId' => $endpoint->toString(),
            'expectedRevision' => $session->revision(), 'sourceGeneration' => $session->viewing()['generation'], 'action' => 'advance',
        ], 'capability');
    }

    public function testAnUnprovenInternalStartCannotAdvance(): void
    {
        $session = $this->session();
        $target = new PublicId()->toString();
        $candidate = $this->candidate($session, $target);
        $candidate['successorStartSeconds'] = null;
        $catalog = $this->createStub(MemberViewingReadInterface::class);
        $catalog->method('successor')->willReturn($candidate);
        $this->expectException(ConflictException::class);
        $this->expectExceptionMessage('no attributable internal start');
        $this->advance($catalog, $this->createStub(EpisodeAdvanceProgressPortInterface::class))->prepare($session, [
            'sourceGeneration' => $session->viewing()['generation'],
            'targetEpisodeId' => $target, 'targetVideoId' => $session->media()->publicId->toString(),
        ]);
    }

    public function testNaturalEndCarriesObservedSourceCompletionToAcknowledgement(): void
    {
        $session = $this->session();
        $session->control('seek', null, null, null, 100.0, null);
        $target = new PublicId()->toString();
        $candidate = $this->candidate($session, $target);
        $candidate['sourceDurationSeconds'] = 100.0;
        $candidate['fileEndSourceEpisodeId'] = new PublicId()->toString();
        $candidate['fileEndSuccessor'] = $candidate['successor'];
        $candidate['fileEndSuccessor']['videoId'] = new PublicId()->toString();
        $catalog = $this->createStub(MemberViewingReadInterface::class);
        $catalog->method('successor')->willReturn($candidate);
        $progress = $this->createMock(EpisodeAdvanceProgressPortInterface::class);
        $progress->expects(self::once())->method('acknowledge')->with(self::callback(
            static fn(EpisodeAdvanceProgress $event): bool => $event->sourceCompletionPositionSeconds === 100.0,
        ));
        $advance = $this->advance($catalog, $progress);
        $payload = $advance->prepare($session, [
            'sourceGeneration' => $session->viewing()['generation'], 'naturalEnd' => true,
            'targetEpisodeId' => $target, 'targetVideoId' => $candidate['fileEndSuccessor']['videoId'],
        ]);
        $advance->apply($session, $payload, 0.0);
        self::assertSame($target, $session->media()->viewing->titleId->toString());
    }

    public function testAnUnprovenNaturalEndIsRejected(): void
    {
        $session = $this->session();
        $target = new PublicId()->toString();
        $candidate = $this->candidate($session, $target);
        $candidate['sourceDurationSeconds'] = null;
        $candidate['fileEndSuccessor'] = $candidate['successor'];
        $catalog = $this->createStub(MemberViewingReadInterface::class);
        $catalog->method('successor')->willReturn($candidate);
        $this->expectException(ConflictException::class);
        $this->expectExceptionMessage('physical playback end cannot be verified');
        $this->advance($catalog, $this->createStub(EpisodeAdvanceProgressPortInterface::class))->prepare($session, [
            'sourceGeneration' => $session->viewing()['generation'], 'naturalEnd' => true,
            'targetEpisodeId' => $target, 'targetVideoId' => $session->media()->publicId->toString(),
        ]);
    }

    public function testPartyPlaybackCannotEnqueuePersonalAdvance(): void
    {
        $session = $this->session();
        $parties = $this->createStub(WatchMembershipPortInterface::class);
        $parties->method('isWatching')->willReturn(true);
        $this->expectException(ConflictException::class);
        $this->expectExceptionMessage('available personal playback');
        $this->advance($this->createStub(MemberViewingReadInterface::class), $this->createStub(EpisodeAdvanceProgressPortInterface::class), $parties)->prepare($session, [
            'sourceGeneration' => $session->viewing()['generation'],
        ]);
    }

    public function testPartyJoinedAfterDispatchSuppressesPersonalWritesButSettlesTheRunner(): void
    {
        $session = $this->session();
        $target = new PublicId()->toString();
        $catalog = $this->createStub(MemberViewingReadInterface::class);
        $catalog->method('successor')->willReturn($this->candidate($session, $target));
        $joined = false;
        $parties = $this->createStub(WatchMembershipPortInterface::class);
        $parties->method('isWatching')->willReturnCallback(static function () use (&$joined): bool {
            return $joined;
        });
        $progress = $this->createMock(EpisodeAdvanceProgressPortInterface::class);
        $progress->expects(self::never())->method('acknowledge');
        $advance = $this->advance($catalog, $progress, $parties);
        $payload = $advance->prepare($session, [
            'sourceGeneration' => $session->viewing()['generation'],
            'targetEpisodeId' => $target, 'targetVideoId' => $session->media()->publicId->toString(),
        ]);
        $joined = true;
        $advance->apply($session, $payload, 95.0);
        self::assertSame($target, $session->media()->viewing->titleId->toString());
        self::assertSame(95.0, $session->getPosition());
    }

    public function testAStaleGenerationCannotCompleteAnything(): void
    {
        $session = $this->session();
        $progress = $this->createMock(EpisodeAdvanceProgressPortInterface::class);
        $progress->expects(self::never())->method('acknowledge');
        $this->expectException(ConflictException::class);
        $this->advance($this->createStub(MemberViewingReadInterface::class), $progress)->apply($session, ['sourceGeneration' => new Uuid()->toString()], 95.0);
    }

    private function session(): ListeningSession
    {
        $session = ListeningSession::create(new Uuid(), [], 0, 95.0);
        $session->control('load', new PlaybackMedia('video', new PublicId(), new PlaybackViewingContext('episode', new PublicId())), null, null, 95.0, PlaybackState::Playing);
        $session->beginViewing();
        $session->commitDestination(new Uuid(), new Uuid(), PlaybackState::Playing, 95.0);
        return $session;
    }

    /** @return array<string,mixed> */
    private function candidate(ListeningSession $session, string $target): array
    {
        return [
            'sourceEpisodeId' => $session->media()->viewing->titleId->toString(),
            'sourceVideoId' => $session->media()->publicId->toString(), 'fileHash' => 'edition',
            'creditsStartSeconds' => 80.0, 'successorStartSeconds' => 90.0,
            'successor' => ['titleId' => $target, 'videoId' => $session->media()->publicId->toString(), 'positionSeconds' => 0.0],
        ];
    }

    private function advance(MemberViewingReadInterface $catalog, EpisodeAdvanceProgressPortInterface $progress, ?WatchMembershipPortInterface $parties = null, ?PlaybackStoreInterface $store = null): EpisodeAdvance
    {
        $scope = $this->createStub(LibraryReadScopeProviderInterface::class);
        $scope->method('forUser')->willReturn(LibraryReadScope::unrestricted());
        $settings = $this->createStub(UserSettingsContractInterface::class);
        $settings->method('setting')->willReturn(new UserSettingView('video.autoplay_next_episode', 'Autoplay', 'boolean', [], true, null, true, true, true, 'default'));
        $titles = $this->createStub(WatchableTitlePortInterface::class);
        $series = new Uuid();
        $episodes = [];
        $titles->method('forProgress')->willReturnCallback(static function (Uuid $member, PublicId $video, string $kind, PublicId $episode) use ($series, &$episodes): WatchableVideo {
            $episodes[$episode->toString()] ??= new Uuid();
            return new WatchableVideo(new Uuid(), 200.0, [], new Uuid(), $episodes[$episode->toString()], null, $series);
        });
        return new EpisodeAdvance($catalog, $scope, $settings, $progress, $titles, $parties ?? $this->createStub(WatchMembershipPortInterface::class), $store ?? $this->createStub(PlaybackStoreInterface::class));
    }
}
