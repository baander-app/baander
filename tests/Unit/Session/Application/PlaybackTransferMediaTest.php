<?php

declare(strict_types=1);

namespace App\Tests\Unit\Session\Application;

use App\Media\Application\Port\PlaybackMediaAccessInterface;
use App\Media\Application\Port\PlaybackMediaUnavailable;
use App\Session\Application\Service\PlaybackTransferMedia;
use App\Session\Domain\Model\ListeningSession\ListeningSession;
use App\Session\Domain\Model\Playback\ObservedPlaybackState;
use App\Session\Domain\Model\Playback\PlaybackMedia;
use App\Session\Domain\Model\Playback\PlaybackState;
use App\Shared\Application\Exception\ConflictException;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class PlaybackTransferMediaTest extends TestCase
{
    /** @return iterable<string,array{PlaybackState,ObservedPlaybackState,bool}> */
    public static function states(): iterable
    {
        yield 'confirmed stop' => [PlaybackState::Stopped, ObservedPlaybackState::Stopped, true];
        yield 'playing' => [PlaybackState::Playing, ObservedPlaybackState::Playing, false];
        yield 'paused' => [PlaybackState::Paused, ObservedPlaybackState::Paused, false];
        yield 'unconfirmed stop' => [PlaybackState::Stopped, ObservedPlaybackState::Unknown, false];
    }

    /** @return iterable<string,array{PlaybackState,ObservedPlaybackState,bool,string,string}> */
    public static function mediaBesideTheQueue(): iterable
    {
        foreach (self::states() as $state => $case) {
            yield 'video, ' . $state => [...$case, 'video', 'assertVideoAccess'];
            yield 'spoken item, ' . $state => [...$case, 'spoken', 'assertSpokenAccess'];
        }
    }

    #[DataProvider('mediaBesideTheQueue')]
    public function testOnlyAConfirmedStopTurnsUnavailableMediaBesideTheQueueIntoAnEmptyHandoff(
        PlaybackState $desired,
        ObservedPlaybackState $observed,
        bool $clears,
        string $kind,
        string $check,
    ): void {
        $session = $this->session($desired, $observed, $kind);
        $media = $session->media();
        $queue = $session->getQueue();
        $position = $session->getPosition();
        $access = $this->createMock(PlaybackMediaAccessInterface::class);
        $access->expects(self::once())->method($check)->willThrowException(new PlaybackMediaUnavailable());
        if (!$clears) {
            $this->expectException(PlaybackMediaUnavailable::class);
        }
        try {
            PlaybackTransferMedia::authorize($session, [$kind], $access);
        } finally {
            self::assertSame($clears ? null : $media, $session->media());
            self::assertSame($queue, $session->getQueue());
            self::assertSame($clears ? 0.0 : $position, $session->getPosition());
        }
    }

    public function testADestinationThatDoesNotPlaySpokenItemsRefusesABookBeforeAccessIsChecked(): void
    {
        $session = $this->session(PlaybackState::Playing, ObservedPlaybackState::Playing, 'spoken');
        $access = $this->createMock(PlaybackMediaAccessInterface::class);
        $access->expects(self::never())->method('assertSpokenAccess');

        $this->expectExceptionObject(new ConflictException('The destination cannot play this media kind.'));
        PlaybackTransferMedia::authorize($session, ['song', 'video', 'volume'], $access);
    }

    public function testInfrastructureFailureKeepsTheStoppedSelection(): void
    {
        $session = $this->session(PlaybackState::Stopped, ObservedPlaybackState::Stopped);
        $media = $session->media();
        $failure = new RuntimeException('Database unavailable');
        $access = $this->createMock(PlaybackMediaAccessInterface::class);
        $access->expects(self::once())->method('assertVideoAccess')->willThrowException($failure);
        try {
            PlaybackTransferMedia::authorize($session, ['video'], $access);
            self::fail('Infrastructure errors must propagate.');
        } catch (RuntimeException $error) {
            self::assertSame($failure, $error);
            self::assertSame($media, $session->media());
        }
    }

    public function testAuthorizedStoppedSelectionRetainsItsMediaAndViewing(): void
    {
        $session = $this->session(PlaybackState::Stopped, ObservedPlaybackState::Stopped);
        $media = $session->media();
        $viewing = $session->viewing();
        $access = $this->createMock(PlaybackMediaAccessInterface::class);
        $access->expects(self::once())->method('assertVideoAccess');
        PlaybackTransferMedia::authorize($session, ['video'], $access);
        self::assertSame($media, $session->media());
        self::assertSame($viewing, $session->viewing());
    }

    public function testStoppedTrackRetainsItsQueueAndAuthorizationRequirement(): void
    {
        $track = new PublicId();
        $session = ListeningSession::create(new Uuid(), [$track->toString()], 0, 25.0);
        $session->control('load', new PlaybackMedia('song', $track), null, null, 25.0, PlaybackState::Stopped);
        $session->commitDestination(new Uuid(), new Uuid(), PlaybackState::Stopped, 25.0);
        $access = $this->createMock(PlaybackMediaAccessInterface::class);
        $access->expects(self::once())->method('assertTrackAccess')->willThrowException(new PlaybackMediaUnavailable());
        $access->expects(self::never())->method('assertVideoAccess');
        try {
            PlaybackTransferMedia::authorize($session, ['song'], $access);
            self::fail('A stopped track still requires authorization.');
        } catch (PlaybackMediaUnavailable) {
            self::assertSame($track->toString(), $session->media()?->publicId->toString());
            self::assertSame([$track->toString()], $session->getQueue());
            self::assertSame(0, $session->getCurrentTrackIndex());
        }
    }

    private function session(PlaybackState $desired, ObservedPlaybackState $observed, string $kind = 'video'): ListeningSession
    {
        $session = ListeningSession::create(new Uuid(), [new PublicId()->toString()], 0, 25.0);
        $session->control('load', new PlaybackMedia($kind, new PublicId()), null, null, 25.0, $desired);
        $session->beginViewing();
        $session->commitDestination(new Uuid(), new Uuid(), $desired, 25.0);
        $session->observePlayback($observed, 25.0);
        return $session;
    }
}
