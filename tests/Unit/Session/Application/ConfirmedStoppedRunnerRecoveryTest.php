<?php

declare(strict_types=1);

namespace App\Tests\Unit\Session\Application;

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
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

final class ConfirmedStoppedRunnerRecoveryTest extends TestCase
{
    private Uuid $owner;
    private Uuid $runner;
    private Uuid $destination;
    private PublicId $track;

    protected function setUp(): void
    {
        $this->owner = new Uuid();
        $this->runner = new Uuid();
        $this->destination = new Uuid();
        $this->track = new PublicId();
    }

    public function testSnapshotReleasesAConfirmedStoppedRunnerAndKeepsMediaQueueCursorAndStoppedState(): void
    {
        $session = $this->stoppedSession();
        $revision = $session->revision();
        $store = $this->store($session);
        $store->expects(self::once())->method('retireConfirmedStoppedBrowser')->with($session)->willReturn(true);
        $store->expects(self::never())->method('retireConfirmedPausedBrowser');
        $store->expects(self::once())->method('saveSession')->with($session);

        $this->snapshot($store);

        self::assertNull($session->activeIncarnationId());
        self::assertNull($session->selectedDestinationId());
        self::assertSame($revision + 1, $session->revision());
        self::assertSame([$this->track->toString()], $session->getQueue());
        self::assertSame($this->track->toString(), $session->media()?->publicId->toString());
        self::assertSame(27.5, $session->getPosition());
        self::assertSame(PlaybackState::Stopped, $session->desiredState());
        self::assertSame('stopped', $session->observedState()->value);
    }

    public function testAStoppedRunnerTheStoreDoesNotConfirmAsGoneKeepsItsPlace(): void
    {
        $session = $this->stoppedSession();
        $revision = $session->revision();
        $store = $this->store($session);
        $store->expects(self::once())->method('retireConfirmedStoppedBrowser')->with($session)->willReturn(false);
        $store->expects(self::never())->method('saveSession');

        $this->snapshot($store);

        self::assertSame($this->runner, $session->activeIncarnationId());
        self::assertSame($this->destination, $session->selectedDestinationId());
        self::assertSame($revision, $session->revision());
        self::assertSame(27.5, $session->getPosition());
    }

    public function testACurrentTransferKeepsTheStoppedRunner(): void
    {
        $session = $this->stoppedSession();
        $revision = $session->revision();
        $store = $this->store($session, [
            'id' => new Uuid()->toString(), 'state' => 'preparing', 'target_available' => true,
            'expires_at' => new DateTimeImmutable('+20 seconds')->format(DATE_ATOM),
        ]);
        $store->expects(self::never())->method('retireConfirmedStoppedBrowser');
        $store->expects(self::never())->method('saveSession');

        $this->snapshot($store);

        self::assertSame($this->runner, $session->activeIncarnationId());
        self::assertSame($revision, $session->revision());
    }

    public function testAStopTheRunnerHasNotConfirmedNeverAsksForItsRetirement(): void
    {
        $session = $this->stoppedSession(confirmed: false);
        $store = $this->store($session);
        $store->expects(self::never())->method('retireConfirmedStoppedBrowser');
        $store->expects(self::never())->method('retireConfirmedPausedBrowser');
        $store->expects(self::never())->method('saveSession');

        $this->snapshot($store);

        self::assertSame($this->runner, $session->activeIncarnationId());
        self::assertSame('playing', $session->observedState()->value);
    }

    public function testEndpointRegistrationReleasesAConfirmedStoppedRunnerInTheSameOperation(): void
    {
        $session = $this->stoppedSession();
        $revision = $session->revision();
        $store = $this->store($session);
        $registration = ['destinationId' => new PublicId()->toString(), 'incarnationId' => new Uuid()->toString(), 'epoch' => 2, 'capability' => 'capability'];
        $order = [];
        $store->expects(self::once())->method('register')->willReturnCallback(static function () use (&$order, $registration): array {
            $order[] = 'register';
            return $registration;
        });
        $store->expects(self::once())->method('retireConfirmedStoppedBrowser')->with($session)->willReturnCallback(static function () use (&$order): bool {
            $order[] = 'retire';
            return true;
        });
        $store->expects(self::once())->method('saveSession')->with($session)->willReturnCallback(static function () use (&$order): void {
            $order[] = 'save';
        });

        $result = $this->coordinator($store)->execute($this->owner, PlaybackOperation::Endpoint, [
            'deviceId' => new Uuid()->toString(), 'endpointId' => new Uuid()->toString(),
        ]);

        self::assertSame(['register', 'retire', 'save'], $order);
        self::assertSame($registration, $result['endpoint']);
        self::assertNull($session->activeIncarnationId());
        self::assertSame($revision + 1, $session->revision());
        self::assertNull($session->selectedDestinationId());
        self::assertSame(PlaybackState::Stopped, $session->desiredState());
        self::assertSame(27.5, $session->getPosition());
    }

    public function testARegistrationFromAnotherPageLeavesARunnerTheStoppedProofReleasesStopped(): void
    {
        $session = $this->stoppedSession();
        $revision = $session->revision();
        $store = $this->store($session);
        $destination = new PublicId()->toString();
        $order = [];
        $store->method('register')->willReturn(['destinationId' => $destination, 'incarnationId' => new Uuid()->toString(), 'epoch' => 2, 'capability' => 'capability']);
        $store->method('endpoint')->willReturn(['id' => $this->runner->toString(), 'public_id' => $destination, 'page_id' => new Uuid()->toString(),
            'destination_id' => $this->destination->toString(), 'retired_at' => '2026-11-11 12:00:00.000000+00:00', 'observed_state' => 'stopped']);
        $store->expects(self::once())->method('retireConfirmedStoppedBrowser')->with($session)->willReturnCallback(static function () use (&$order): bool {
            $order[] = 'proof';
            return true;
        });
        $store->expects(self::once())->method('supersedeIncarnationCommands')->with($this->runner->toString())->willReturnCallback(static function () use (&$order): void {
            $order[] = 'release';
        });
        $store->expects(self::once())->method('retireIncarnation')->with($this->runner->toString(), true);
        $store->expects(self::once())->method('saveSession')->with($session);

        $this->coordinator($store)->execute($this->owner, PlaybackOperation::Endpoint, [
            'deviceId' => new Uuid()->toString(), 'endpointId' => new Uuid()->toString(), 'pageId' => new Uuid()->toString(),
        ]);

        self::assertSame(['proof', 'release'], $order);
        self::assertNull($session->activeIncarnationId());
        self::assertSame($revision + 1, $session->revision());
        self::assertSame(PlaybackState::Stopped, $session->desiredState());
        self::assertSame('stopped', $session->observedState()->value);
        self::assertSame(27.5, $session->getPosition());
    }

    public function testControlReleasesAGoneStoppedRunnerAfterTheRevisionCheckAndRetainsTheRequest(): void
    {
        $session = $this->stoppedSession();
        $revision = $session->revision();
        $store = $this->store($session);
        $store->expects(self::once())->method('retireConfirmedStoppedBrowser')->with($session)->willReturn(true);
        $store->expects(self::never())->method('endpoint');
        $store->expects(self::once())->method('insertCommand')->with(self::callback(
            static fn(array $command): bool => $command['type'] === 'play' && $command['incarnation_id'] === null && $command['revision'] === $revision + 2,
        ));

        $this->coordinator($store)->execute($this->owner, PlaybackOperation::Control, [
            'requestId' => new Uuid()->toString(), 'expectedRevision' => $revision, 'action' => 'play',
        ]);

        self::assertNull($session->activeIncarnationId());
        self::assertSame(PlaybackState::Playing, $session->desiredState());
        self::assertSame(27.5, $session->getPosition());
    }

    public function testTransferReleasesAGoneStoppedRunnerAndStartsItsTargetWithoutASource(): void
    {
        $session = $this->stoppedSession();
        $revision = $session->revision();
        $target = new Uuid();
        $store = $this->store($session);
        $store->expects(self::once())->method('retireConfirmedStoppedBrowser')->with($session)->willReturn(true);
        $store->method('endpoint')->willReturn([
            'id' => $target->toString(), 'destination_id' => new Uuid()->toString(), 'epoch' => 1, 'kind' => 'browser',
            'capabilities' => ['song', 'video'], 'available' => true, 'retired_at' => null, 'observed_state' => 'unknown',
        ]);
        $store->expects(self::once())->method('saveTransfer')->with(self::callback(
            static fn(array $transfer): bool => $transfer['source_incarnation_id'] === null
                && $transfer['target_incarnation_id'] === $target->toString() && $transfer['state'] === 'preparing',
        ));
        $store->expects(self::once())->method('insertCommand')->with(self::callback(
            static fn(array $command): bool => $command['type'] === 'prepare' && $command['incarnation_id'] === $target->toString(),
        ));

        $this->coordinator($store)->execute($this->owner, PlaybackOperation::Transfer, [
            'requestId' => new Uuid()->toString(), 'expectedRevision' => $revision, 'targetIncarnationId' => $target->toString(),
        ]);

        self::assertNull($session->activeIncarnationId());
        self::assertSame(27.5, $session->getPosition());
    }

    /** @param array<string,mixed> $input */
    #[DataProvider('guardedRequests')]
    public function testAStaleRevisionIsRefusedBeforeAnyRelease(PlaybackOperation $operation, array $input): void
    {
        $session = $this->stoppedSession();
        $store = $this->store($session);
        $store->expects(self::never())->method('retireConfirmedStoppedBrowser');
        $store->expects(self::never())->method('saveSession');

        try {
            $this->coordinator($store)->execute($this->owner, $operation, ['requestId' => new Uuid()->toString(), 'expectedRevision' => $session->revision() + 1] + $input);
            self::fail('A request against another revision was accepted.');
        } catch (ConflictException $error) {
            self::assertSame('Playback revision conflict.', $error->getMessage());
        }

        self::assertSame($this->runner, $session->activeIncarnationId());
    }

    /** @return iterable<string,array{PlaybackOperation,array<string,mixed>}> */
    public static function guardedRequests(): iterable
    {
        yield 'control' => [PlaybackOperation::Control, ['action' => 'play']];
        yield 'transfer' => [PlaybackOperation::Transfer, ['targetIncarnationId' => new Uuid()->toString()]];
    }

    public function testARequestDuringATransferReleasesNothing(): void
    {
        $session = $this->stoppedSession();
        $store = $this->store($session, [
            'id' => new Uuid()->toString(), 'state' => 'preparing', 'target_available' => true,
            'expires_at' => new DateTimeImmutable('+20 seconds')->format(DATE_ATOM),
        ]);
        $store->expects(self::never())->method('retireConfirmedStoppedBrowser');
        $store->method('register')->willReturn(['incarnationId' => new Uuid()->toString()]);

        $this->coordinator($store)->execute($this->owner, PlaybackOperation::Endpoint, [
            'deviceId' => new Uuid()->toString(), 'endpointId' => new Uuid()->toString(),
        ]);

        self::assertSame($this->runner, $session->activeIncarnationId());
    }

    private function stoppedSession(bool $confirmed = true): ListeningSession
    {
        $session = ListeningSession::create($this->owner, [$this->track->toString()], 0, 27.5);
        $session->control('load', new PlaybackMedia('song', $this->track), null, null, null, PlaybackState::Playing);
        $session->commitDestination($this->runner, $this->destination, PlaybackState::Playing, 27.5);
        $session->control('stop', null, null, null, null, null);
        if ($confirmed) {
            $session->confirmControl(false, null);
        }
        return $session;
    }

    /** @param array<string,mixed>|null $transfer */
    private function store(ListeningSession $session, ?array $transfer = null): MockObject&PlaybackStoreInterface
    {
        $store = $this->createMock(PlaybackStoreInterface::class);
        $store->method('lockSession')->willReturn($session);
        $store->method('currentTransfer')->willReturn($transfer);
        $store->method('pendingControl')->willReturn(null);
        $store->method('snapshot')->willReturn([]);
        return $store;
    }

    private function snapshot(PlaybackStoreInterface $store): void
    {
        $this->coordinator($store)->execute($this->owner, PlaybackOperation::Snapshot, []);
    }

    private function coordinator(PlaybackStoreInterface $store): PlaybackCoordinator
    {
        $transactions = $this->createStub(TransactionPortInterface::class);
        $transactions->method('run')->willReturnCallback(static fn(callable $operation): mixed => $operation());
        return new PlaybackCoordinator($store, $transactions, $this->createStub(PlaybackMediaAccessInterface::class));
    }
}
