<?php

declare(strict_types=1);

namespace App\Tests\Unit\Download\Domain\Model;

use App\Download\Domain\Model\CancellationReason;
use App\Download\Domain\Model\DownloadEstimate;
use App\Download\Domain\Model\DownloadSelection;
use App\Download\Domain\Model\DownloadState;
use App\Download\Domain\Model\EstimateState;
use App\Download\Domain\Model\OfflineDownload;
use App\Download\Domain\Model\PreparationStage;
use App\Download\Domain\Model\SourcePin;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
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
        $queued = DownloadEstimate::request(new Uuid(), 'cache-key');
        $finished = DownloadEstimate::request(new Uuid(), 'cache-key');
        $finished->getState()->state = EstimateState::Ready;

        self::assertTrue($queued->cancel(CancellationReason::Member));
        self::assertFalse($queued->cancel(CancellationReason::AccountDeparted), 'A cancelled estimate keeps its first reason.');
        self::assertFalse($finished->cancel(CancellationReason::Member));
        self::assertSame([EstimateState::Cancelled, CancellationReason::Member], [$queued->getEstimateState(), $queued->getReason()]);
        self::assertSame(EstimateState::Ready, $finished->getEstimateState());
    }
}
