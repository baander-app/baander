<?php

declare(strict_types=1);

namespace App\Tests\Unit\Download\Domain\Model;

use App\Download\Domain\Model\CancellationReason;
use App\Download\Domain\Model\DownloadEstimate;
use App\Download\Domain\Model\DownloadSelection;
use App\Download\Domain\Model\DownloadState;
use App\Download\Domain\Model\EstimateRequest;
use App\Download\Domain\Model\EstimateResult;
use App\Download\Domain\Model\EstimateState;
use App\Download\Domain\Model\FailureReason;
use App\Download\Domain\Model\FetchConfirmation;
use App\Download\Domain\Model\OfflineDownload;
use App\Download\Domain\Model\PauseReason;
use App\Download\Domain\Model\PreparationStage;
use App\Download\Domain\Model\QueueReason;
use App\Download\Domain\Model\RateMode;
use App\Download\Domain\Model\ScoreBasis;
use App\Download\Domain\Model\SourcePin;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class OfflineDownloadTest extends TestCase
{
    /** @return iterable<string, array{DownloadState, ?DownloadState, ?CancellationReason}> the state, and the state and reason after the withdrawal, if it changes anything */
    public static function withdrawals(): iterable
    {
        yield 'queued' => [DownloadState::Queued, DownloadState::Cancelled, CancellationReason::AccountDeparted];
        yield 'preparing' => [DownloadState::Preparing, DownloadState::Cancelled, CancellationReason::AccountDeparted];
        yield 'paused' => [DownloadState::Paused, DownloadState::Cancelled, CancellationReason::AccountDeparted];
        yield 'ready' => [DownloadState::Ready, DownloadState::Released, null];
        yield 'fetched' => [DownloadState::Fetched, DownloadState::Released, null];
        yield 'expired' => [DownloadState::Expired, null, null];
        yield 'failed' => [DownloadState::Failed, null, null];
        yield 'cancelled' => [DownloadState::Cancelled, null, null];
        yield 'released' => [DownloadState::Released, null, null];
    }

    #[DataProvider('withdrawals')]
    public function testAWithdrawalEndsADownloadByItsState(DownloadState $from, ?DownloadState $to, ?CancellationReason $reason): void
    {
        $download = OfflineDownload::request(new Uuid(), new PublicId(), new Uuid(), DownloadSelection::original(), new SourcePin('sha256:' . str_repeat('cd', 32), 4096, 1_765_000_000), 'request');
        $download->getState()->state = $from;
        $download->getState()->stage = $from === DownloadState::Preparing ? PreparationStage::Video : null;
        $download->getState()->reason = null;

        $changed = $download->withdraw(CancellationReason::AccountDeparted);

        self::assertSame($to !== null, $changed);
        self::assertSame($to ?? $from, $download->getDownloadState());
        self::assertSame($reason, $download->getReason());
        self::assertNull($download->getStage());
    }

    public function testAConversionWaitsForASlot(): void
    {
        $download = self::conversion();

        self::assertSame([DownloadState::Queued, 'slot', 0, 0], [$download->getDownloadState(), $download->getReason()?->value, $download->getProgressPercent(), $download->getGeneration()]);
    }

    public function testAnOriginalTakesNoSlotAndIsPreparedByItsChecksum(): void
    {
        $download = OfflineDownload::request(new Uuid(), new PublicId(), new Uuid(), DownloadSelection::original(), self::pin(), 'request');

        self::assertSame([DownloadState::Preparing, PreparationStage::Checksum, null], [$download->getDownloadState(), $download->getStage(), $download->getReason()]);
        self::assertSame(0, $download->getReservedBytes());
    }

    public function testAConversionReservesTwiceItsEstimatedSizeAndWaitsForStorageUntilAdmitted(): void
    {
        $download = self::conversion();
        $download->reserve(1_000_000_000);

        self::assertTrue($download->waitFor(QueueReason::Storage));
        self::assertFalse($download->waitFor(QueueReason::Storage), 'It already waits for storage.');
        self::assertSame([QueueReason::Storage, 2_200_000_000], [$download->getReason(), $download->getReservedBytes()]);
        self::assertTrue($download->waitFor(QueueReason::Slot));
        self::assertSame([DownloadState::Queued, QueueReason::Slot, 2_200_000_000], [$download->getDownloadState(), $download->getReason(), $download->getReservedBytes()]);
    }

    public function testOnlyAQueuedDownloadChangesWhatItWaitsFor(): void
    {
        $download = self::conversion();
        $download->getState()->state = DownloadState::Paused;
        $download->getState()->reason = PauseReason::LivePlayback;

        self::assertFalse($download->waitFor(QueueReason::Storage));
        self::assertSame([DownloadState::Paused, PauseReason::LivePlayback], [$download->getDownloadState(), $download->getReason()]);
    }

    public function testAReservationTheStorageLimitCanNeverHoldFailsTheDownload(): void
    {
        $download = self::conversion();
        $download->reserve(1_000_000_000);

        $download->failForStorage();

        self::assertSame([DownloadState::Failed, FailureReason::ServerStorageFull, 2_200_000_000], [$download->getDownloadState(), $download->getReason(), $download->getReservedBytes()]);
    }

    public function testAnOriginalReservesNothing(): void
    {
        $download = OfflineDownload::request(new Uuid(), new PublicId(), new Uuid(), DownloadSelection::original(), self::pin(), 'request');

        $this->expectException(\LogicException::class);
        $download->reserve(4096);
    }

    /** @return iterable<string, array{DownloadState, bool}> the state, and whether the member's cancellation changes it */
    public static function cancellations(): iterable
    {
        yield 'queued' => [DownloadState::Queued, true];
        yield 'preparing' => [DownloadState::Preparing, true];
        yield 'paused' => [DownloadState::Paused, true];
        yield 'ready' => [DownloadState::Ready, true];
        yield 'fetched' => [DownloadState::Fetched, true];
        yield 'expired' => [DownloadState::Expired, false];
        yield 'failed' => [DownloadState::Failed, false];
        yield 'cancelled' => [DownloadState::Cancelled, false];
        yield 'released' => [DownloadState::Released, false];
    }

    #[DataProvider('cancellations')]
    public function testTheMembersCancellationEndsWorkAndThePreparedFileAlike(DownloadState $from, bool $changes): void
    {
        $download = self::conversion();
        $download->getState()->state = $from;
        $download->getState()->stage = $from === DownloadState::Preparing ? PreparationStage::Video : null;
        $download->getState()->reason = null;

        self::assertSame($changes, $download->cancel());
        self::assertSame($changes ? [DownloadState::Cancelled, CancellationReason::Member] : [$from, null], [$download->getDownloadState(), $download->getReason()]);
        self::assertNull($download->getStage());
    }

    public function testAFailedDownloadIsQueuedAgainFromTheStartOfTheQueue(): void
    {
        $download = self::conversion();
        $download->getState()->state = DownloadState::Failed;
        $download->getState()->stage = PreparationStage::Video;
        $download->getState()->reason = FailureReason::EncodeFailed;
        $download->getState()->progressPercent = 40;
        $download->getState()->queuedAt = new DateTimeImmutable('2026-12-01 12:00:00');

        self::assertTrue($download->requeue());

        self::assertSame([DownloadState::Queued, QueueReason::Slot, null, 0], [$download->getDownloadState(), $download->getReason(), $download->getStage(), $download->getProgressPercent()]);
        self::assertGreaterThan(new DateTimeImmutable('2026-12-17 00:00:00'), $download->getState()->queuedAt, 'It joins the back of the queue.');
    }

    public function testAFailedOriginalIsPreparedByItsChecksumAgainWithoutJoiningTheQueue(): void
    {
        $download = OfflineDownload::request(new Uuid(), new PublicId(), new Uuid(), DownloadSelection::original(), self::pin(), 'request');
        $download->getState()->state = DownloadState::Failed;
        $download->getState()->stage = PreparationStage::Checksum;
        $download->getState()->reason = FailureReason::SourceUnavailable;
        $download->getState()->progressPercent = 60;

        self::assertTrue($download->requeue());

        self::assertSame([DownloadState::Preparing, PreparationStage::Checksum, null, 0], [$download->getDownloadState(), $download->getStage(), $download->getReason(), $download->getProgressPercent()]);
        self::assertTrue($download->awaitsChecksum());
    }

    public function testOnlyAnOriginalBeingPreparedAwaitsItsChecksum(): void
    {
        $original = OfflineDownload::request(new Uuid(), new PublicId(), new Uuid(), DownloadSelection::original(), self::pin(), 'request');
        $conversion = self::conversion();
        $conversion->getState()->state = DownloadState::Preparing;
        $conversion->getState()->stage = PreparationStage::Checksum;

        self::assertTrue($original->awaitsChecksum());
        self::assertFalse($conversion->awaitsChecksum());
        $original->getState()->state = DownloadState::Ready;
        $original->getState()->stage = null;
        self::assertFalse($original->awaitsChecksum());
    }

    public function testConfirmingAFetchWithTheFilesChecksumStartsTheGracePeriodOnce(): void
    {
        $download = self::ready();

        $checksum = strtoupper(str_repeat('ab', 32));
        $confirmed = $download->confirmFetch($checksum, 24);
        $fetchedAt = $download->getState()->fetchedAt;
        $purgeAfter = $download->getState()->purgeAfter;
        $repeated = $download->confirmFetch(str_repeat('ab', 32), 48);

        self::assertSame([FetchConfirmation::Confirmed, FetchConfirmation::Repeated], [$confirmed, $repeated]);
        self::assertSame(DownloadState::Fetched, $download->getDownloadState());
        self::assertNotNull($fetchedAt);
        self::assertEquals($fetchedAt->modify('+24 hours'), $purgeAfter);
        self::assertSame([$fetchedAt, $purgeAfter], [$download->getState()->fetchedAt, $download->getState()->purgeAfter], 'A repeat keeps the grace period it started.');
    }

    public function testAFetchWithAnotherChecksumKeepsTheDownloadAsItWas(): void
    {
        $download = self::ready();

        $checksum = str_repeat('cd', 32);
        self::assertSame(FetchConfirmation::ChecksumMismatch, $download->confirmFetch($checksum, 24));

        self::assertSame(DownloadState::Ready, $download->getDownloadState());
        self::assertNull($download->getState()->purgeAfter);
    }

    /** @return iterable<string, array{DownloadState, FetchConfirmation}> */
    public static function unconfirmable(): iterable
    {
        yield 'queued' => [DownloadState::Queued, FetchConfirmation::NotReady];
        yield 'preparing' => [DownloadState::Preparing, FetchConfirmation::NotReady];
        yield 'paused' => [DownloadState::Paused, FetchConfirmation::NotReady];
        yield 'failed' => [DownloadState::Failed, FetchConfirmation::NotReady];
        yield 'cancelled' => [DownloadState::Cancelled, FetchConfirmation::Gone];
        yield 'released' => [DownloadState::Released, FetchConfirmation::Gone];
        yield 'expired' => [DownloadState::Expired, FetchConfirmation::Gone];
    }

    #[DataProvider('unconfirmable')]
    public function testOnlyADownloadThatHoldsItsFileIsConfirmed(DownloadState $state, FetchConfirmation $answer): void
    {
        $download = self::ready();
        $download->getState()->state = $state;

        $checksum = str_repeat('ab', 32);
        self::assertSame($answer, $download->confirmFetch($checksum, 24));
        self::assertSame($state, $download->getDownloadState());
        self::assertNull($download->getState()->fetchedAt);
    }

    public function testAGracePeriodLastsAtLeastAnHour(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        self::ready()->confirmFetch(str_repeat('ab', 32), 0);
    }

    public function testOnlyAFailedDownloadIsQueuedAgain(): void
    {
        $download = self::conversion();
        $download->getState()->state = DownloadState::Cancelled;
        $download->getState()->reason = CancellationReason::Member;

        self::assertFalse($download->requeue());
        self::assertSame(DownloadState::Cancelled, $download->getDownloadState());
    }

    public function testASourcePinMatchesTheSameFileOnly(): void
    {
        self::assertTrue(self::pin()->matches(self::pin()));
        self::assertFalse(self::pin()->matches(new SourcePin('sha256:' . str_repeat('cd', 32), 4097, 1_765_000_000)));
        self::assertFalse(self::pin()->matches(new SourcePin('sha256:' . str_repeat('cd', 32), 4096, 1_765_000_001)));
    }

    public function testAnEstimateIsCancelledOnlyWhileItRuns(): void
    {
        $queued = DownloadEstimate::request(new Uuid(), new Uuid(), 'sample-key', 'cache-key', self::estimateRequest());
        $finished = DownloadEstimate::request(new Uuid(), new Uuid(), 'sample-key', 'cache-key', self::estimateRequest());
        $finished->getState()->state = EstimateState::Ready;

        self::assertTrue($queued->cancel(CancellationReason::Member));
        self::assertFalse($queued->cancel(CancellationReason::AccountDeparted), 'A cancelled estimate keeps its first reason.');
        self::assertFalse($finished->cancel(CancellationReason::Member));
        self::assertSame([EstimateState::Cancelled, CancellationReason::Member], [$queued->getEstimateState(), $queued->getReason()]);
        self::assertSame(EstimateState::Ready, $finished->getEstimateState());
    }

    public function testAnEndedEstimateIsMeasuredAgainUnlessItsResultIsStillFresh(): void
    {
        $now = new DateTimeImmutable();
        $failed = DownloadEstimate::request(new Uuid(), new Uuid(), 'sample-key', 'cache-key', self::estimateRequest());
        $failed->getState()->state = EstimateState::Failed;
        $fresh = DownloadEstimate::measured(new Uuid(), new Uuid(), 'sample-key', 'cache-key', self::estimateRequest(), new EstimateResult(1_000_000, 6, 'vmaf_v1.0.16_3d0h', 93.5, 88.0, ScoreBasis::Sdr));
        $stale = DownloadEstimate::measured(new Uuid(), new Uuid(), 'sample-key', 'cache-key', self::estimateRequest(), new EstimateResult(1_000_000, 6, 'vmaf_v1.0.16_3d0h', 93.5, 88.0, ScoreBasis::Sdr));
        $stale->getState()->updatedAt = $now->modify('-31 days');

        self::assertFalse(DownloadEstimate::request(new Uuid(), new Uuid(), 'sample-key', 'cache-key', self::estimateRequest())->requeue($now), 'A waiting estimate is already measured next.');
        self::assertTrue($failed->requeue($now));
        self::assertFalse($fresh->requeue($now));
        self::assertTrue($stale->requeue($now));
        self::assertSame([EstimateState::Queued, null, 0], [$stale->getEstimateState(), $stale->getResult(), $stale->getProgressPercent()]);
    }

    public function testADownloadReservesItsEstimatedSizeTwiceOverWithRoomToSpare(): void
    {
        self::assertSame(2_200_000_000, OfflineDownload::reservationFor(1_000_000_000));
        self::assertSame(3, OfflineDownload::reservationFor(1));
        self::assertSame(PHP_INT_MAX, OfflineDownload::reservationFor(PHP_INT_MAX), 'A size beyond an integer stays a size.');
    }

    public function testAnEstimateResultScoresWithinTheModelsRange(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new EstimateResult(1_000_000, 6, 'vmaf_v1.0.16_3d0h', 101.0, 88.0, ScoreBasis::Sdr);
    }

    private static function conversion(): OfflineDownload
    {
        return OfflineDownload::request(new Uuid(), new PublicId(), new Uuid(), DownloadSelection::converted('720p', 'h264', RateMode::Bitrate, 4_000_000, [1]), self::pin(), 'request');
    }

    private static function ready(): OfflineDownload
    {
        $download = self::conversion();
        $download->getState()->state = DownloadState::Ready;
        $download->getState()->reason = null;
        $download->getState()->fileBytes = 4096;
        $download->getState()->sha256 = str_repeat('ab', 32);
        $download->getState()->readyAt = new DateTimeImmutable();

        return $download;
    }

    private static function pin(): SourcePin
    {
        return new SourcePin('sha256:' . str_repeat('cd', 32), 4096, 1_765_000_000);
    }

    private static function estimateRequest(): EstimateRequest
    {
        return new EstimateRequest(
            new SourcePin('sha256:' . str_repeat('ef', 32), 4096, 1_765_000_000),
            DownloadSelection::converted('720p', 'h264', RateMode::Quality, 3, [1]),
            'vmaf_v1.0.16_3d0h',
        );
    }
}
