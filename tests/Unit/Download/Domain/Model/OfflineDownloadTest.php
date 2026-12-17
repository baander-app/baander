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
use App\Download\Domain\Model\OfflineDownload;
use App\Download\Domain\Model\PreparationStage;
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

    public function testARequestWaitsForASlot(): void
    {
        $download = OfflineDownload::request(new Uuid(), new PublicId(), new Uuid(), DownloadSelection::original(), new SourcePin('sha256:' . str_repeat('cd', 32), 4096, 1_765_000_000), 'request');

        self::assertSame([DownloadState::Queued, 'slot', 0, 0], [$download->getDownloadState(), $download->getReason()?->value, $download->getProgressPercent(), $download->getGeneration()]);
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
    }

    public function testAnEstimateResultScoresWithinTheModelsRange(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new EstimateResult(1_000_000, 6, 'vmaf_v1.0.16_3d0h', 101.0, 88.0, ScoreBasis::Sdr);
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
