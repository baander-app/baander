<?php

declare(strict_types=1);

namespace App\Tests\Unit\Session\Application\Service;

use App\Catalog\Application\Dto\VideoSourceMetadata;
use App\Catalog\Application\Dto\VideoSubtitleAsset;
use App\Catalog\Application\Port\VideoSubtitleInventoryPort;
use App\Media\Application\Port\MediaReadScopeProviderInterface;
use App\Media\Application\Port\PlaybackMediaAccessInterface;
use App\Session\Application\Port\PlaybackOperation;
use App\Session\Application\Port\PlaybackStoreInterface;
use App\Session\Application\Service\PlaybackCoordinator;
use App\Session\Domain\Model\ListeningSession\ListeningSession;
use App\Session\Domain\Model\Playback\PlaybackMedia;
use App\Session\Domain\Model\Playback\PlaybackState;
use App\Shared\Application\Exception\ConflictException;
use App\Shared\Application\Port\TransactionPortInterface;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use App\Shared\Domain\ValueObject\MediaReadScope;
use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\Stub;

final class SubtitleCoordinationTest extends TestCase
{
    public function testSelectionIsAuthorizedRevisionBoundAndIncludedInCommand(): void
    {
        $owner = new Uuid();
        $video = new PublicId();
        $session = $this->session($owner, $video);
        $store = $this->store($session);
        $commands = [];
        $store->method('insertCommand')->willReturnCallback(static function (array $command) use (&$commands): void {
            $commands[] = $command;
        });
        $access = $this->createMock(PlaybackMediaAccessInterface::class);
        $access->expects(self::atLeastOnce())->method('assertVideoAccess')->with($owner, $video);
        $service = $this->service($store, $access, $owner, $video);
        $service->execute($owner, PlaybackOperation::Control, [
            'requestId' => new Uuid()->toString(), 'expectedRevision' => $session->revision(), 'action' => 'subtitle',
            'media' => ['kind' => 'video', 'publicId' => $video->toString(), 'selectedSubtitleKey' => 's2', 'subtitleOffsetMs' => 700],
            'persistSubtitlePreference' => false,
        ]);
        $selected = $session->media();
        self::assertNotNull($selected);
        self::assertSame('s2', $selected->selectedSubtitleKey);
        self::assertSame('source-revision', $selected->selectedSubtitleRevision);
        self::assertSame(42.0, $session->getPosition());
        self::assertSame(PlaybackState::Paused, $session->desiredState());
        self::assertSame('subtitle', $commands[0]['type']);
        self::assertSame('s2', $commands[0]['payload']['media']['selectedSubtitleKey']);
        self::assertSame('source-revision', $commands[0]['payload']['media']['selectedSubtitleRevision']);
        self::assertSame(700, $commands[0]['payload']['media']['subtitleOffsetMs']);
        self::assertFalse($commands[0]['payload']['persistSubtitlePreference']);
        self::assertSame($session->revision(), $commands[0]['revision']);
    }

    public function testStaleRevisionCannotChangeSelection(): void
    {
        $owner = new Uuid();
        $video = new PublicId();
        $session = $this->session($owner, $video);
        $service = $this->service($this->store($session), $this->createStub(PlaybackMediaAccessInterface::class), $owner, $video);
        $this->expectException(ConflictException::class);
        $service->execute($owner, PlaybackOperation::Control, [
            'requestId' => new Uuid()->toString(), 'expectedRevision' => 0, 'action' => 'subtitle',
            'media' => ['kind' => 'video', 'publicId' => $video->toString(), 'selectedSubtitleKey' => 'off'],
        ]);
    }

    public function testAnotherVideoCannotReceiveTheCurrentSelection(): void
    {
        $owner = new Uuid();
        $video = new PublicId();
        $session = $this->session($owner, $video);
        $service = $this->service($this->store($session), $this->createStub(PlaybackMediaAccessInterface::class), $owner, $video);
        $this->expectException(ConflictException::class);
        $this->expectExceptionMessage('target has changed');
        $service->execute($owner, PlaybackOperation::Control, [
            'requestId' => new Uuid()->toString(), 'expectedRevision' => $session->revision(), 'action' => 'subtitle',
            'media' => ['kind' => 'video', 'publicId' => new PublicId()->toString(), 'selectedSubtitleKey' => 'off'],
        ]);
    }

    public function testChangedSourceRevisionIsRejectedBeforeTransfer(): void
    {
        $owner = new Uuid();
        $video = new PublicId();
        $session = $this->session($owner, $video, new PlaybackMedia('video', $video, selectedSubtitleKey: 's2', selectedSubtitleRevision: 'old-source'));
        $store = $this->store($session);
        $store->method('endpoint')->willReturn($this->target(true));
        $service = $this->service($store, $this->createStub(PlaybackMediaAccessInterface::class), $owner, $video);
        $this->expectException(ConflictException::class);
        $this->expectExceptionMessage('source changed');
        $service->execute($owner, PlaybackOperation::Transfer, [
            'requestId' => new Uuid()->toString(), 'expectedRevision' => $session->revision(), 'targetIncarnationId' => new Uuid()->toString(),
        ]);
    }

    public function testTransferCarriesSelectionAndTargetRendererCapability(): void
    {
        foreach ([true, false] as $supported) {
            $owner = new Uuid();
            $video = new PublicId();
            $session = $this->session($owner, $video, new PlaybackMedia('video', $video, selectedSubtitleKey: 's2', selectedSubtitleRevision: 'source-revision'));
            $store = $this->store($session);
            $target = $this->target($supported);
            $store->method('endpoint')->willReturn($target);
            $commands = [];
            $store->method('insertCommand')->willReturnCallback(static function (array $command) use (&$commands): void {
                $commands[] = $command;
            });
            $service = $this->service($store, $this->createStub(PlaybackMediaAccessInterface::class), $owner, $video);
            $service->execute($owner, PlaybackOperation::Transfer, [
                'requestId' => new Uuid()->toString(), 'expectedRevision' => $session->revision(), 'targetIncarnationId' => $target['id'],
            ]);
            self::assertSame('prepare', $commands[0]['type']);
            self::assertSame('s2', $commands[0]['payload']['media']['selectedSubtitleKey']);
            self::assertSame($supported, $commands[0]['payload']['subtitleRendererSupported']);
        }
    }

    /** @return iterable<string, array{string, string, ?string, ?string}> */
    public static function resumedSelections(): iterable
    {
        yield 'stopped load resolves defaults again' => ['stopped', 'load', null, null];
        yield 'released load resolves defaults again' => ['released', 'load', null, null];
        yield 'live paused load retains selection' => ['live', 'load', null, 's2'];
        yield 'stopped explicit Off survives load' => ['stopped', 'load', 'off', 'off'];
        yield 'released explicit selection survives load' => ['released', 'load', 's2', 's2'];
        yield 'released Play retains selection' => ['released', 'play', null, 's2'];
        yield 'released Seek retains selection' => ['released', 'seek', null, 's2'];
    }

    #[DataProvider('resumedSelections')]
    public function testOnlyFreshImplicitLoadsDiscardThePreviousSubtitle(string $state, string $action, ?string $incoming, ?string $expected): void
    {
        $owner = new Uuid();
        $video = new PublicId();
        $session = $this->session($owner, $video, new PlaybackMedia('video', $video, selectedSubtitleKey: 's2', selectedSubtitleRevision: 'source-revision'));
        $target = $this->target(true);
        $session->commitDestination(Uuid::fromString($target['id']), new Uuid(), PlaybackState::Paused, 42.0);
        if ($state === 'stopped') {
            $session->control('stop', null, null, null, null, null);
        } elseif ($state === 'released') {
            $session->releaseGoneIncarnation(releaseRunner: true, sourceStopped: true);
        }
        $store = $this->store($session);
        $store->method('endpoint')->willReturn($target);
        $service = $this->service($store, $this->createStub(PlaybackMediaAccessInterface::class), $owner, $video);
        $input = ['requestId' => new Uuid()->toString(), 'expectedRevision' => $session->revision(), 'action' => $action];
        if ($action === 'load') {
            $input['media'] = ['kind' => 'video', 'publicId' => $video->toString()];
            $input['desiredState'] = 'playing';
            if ($incoming !== null) {
                $input['media']['selectedSubtitleKey'] = $incoming;
            }
        } elseif ($action === 'seek') {
            $input['position'] = 43.0;
        }
        $service->execute($owner, PlaybackOperation::Control, $input);
        self::assertSame($expected, $session->media()?->selectedSubtitleKey);
        self::assertSame($expected === 's2' ? 'source-revision' : null, $session->media()?->selectedSubtitleRevision);
        self::assertSame($action === 'seek' ? 43.0 : 42.0, $session->getPosition());
    }

    private function session(Uuid $owner, PublicId $video, ?PlaybackMedia $media = null): ListeningSession
    {
        $session = ListeningSession::create($owner, [], 0, 0.0);
        $session->control('load', $media ?? new PlaybackMedia('video', $video), null, null, 42.0, PlaybackState::Paused);
        return $session;
    }

    private function store(ListeningSession $session): Stub&PlaybackStoreInterface
    {
        $store = $this->createStub(PlaybackStoreInterface::class);
        $store->method('lockSession')->willReturn($session);
        $store->method('snapshot')->willReturn([]);
        return $store;
    }

    /** @return array<string, mixed> */
    private function target(bool $supported): array
    {
        return ['id' => new Uuid()->toString(), 'destination_id' => new Uuid()->toString(), 'available' => true,
            'epoch' => 1, 'capabilities' => $supported ? ['video', 'subtitle-rendering'] : ['video']];
    }

    private function service(PlaybackStoreInterface $store, PlaybackMediaAccessInterface $access, Uuid $owner, PublicId $video): PlaybackCoordinator
    {
        $transactions = $this->createStub(TransactionPortInterface::class);
        $transactions->method('run')->willReturnCallback(static fn(callable $operation): mixed => $operation());
        $scope = MediaReadScope::authenticated($owner, LibraryReadScope::unrestricted());
        $scopes = $this->createStub(MediaReadScopeProviderInterface::class);
        $scopes->method('forUser')->willReturn($scope);
        $source = new VideoSourceMetadata(new Uuid(), $video->toString(), '/media/baander.app/video.mkv', 'video.mkv', 1, 'video/x-matroska', 'source-revision', 'matroska', 'h264', 0, [], 1920, 1080, 24.0, 90.0);
        $inventory = $this->createStub(VideoSubtitleInventoryPort::class);
        $inventory->method('resolve')->willReturn(new VideoSubtitleAsset($source, 's2', 'subrip', 'embedded', 'source-revision', 2));
        return new PlaybackCoordinator($store, $transactions, $access, subtitles: $inventory, scopes: $scopes);
    }
}
