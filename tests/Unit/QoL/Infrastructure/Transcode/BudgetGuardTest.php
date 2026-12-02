<?php

declare(strict_types=1);

namespace App\Tests\Unit\QoL\Infrastructure\Transcode;

use App\QoL\Domain\Exception\StreamBudgetExhausted;
use App\QoL\Domain\Model\GovernorState;
use App\QoL\Domain\Service\LearningModel;
use App\QoL\Domain\Service\StreamGovernor;
use App\Tests\Fixtures\QoL\InMemoryAlgorithmProfileStore;
use App\QoL\Domain\ValueObject\UtilizationSample;
use App\QoL\Infrastructure\Transcode\BudgetGuard;
use App\Shared\Domain\Model\Uuid;
use App\Transcode\Infrastructure\FFmpeg\WorkerEncoderCapabilitiesSnapshotStore;
use App\Transcode\Infrastructure\Transcode\QualityLadderPort;
use PHPUnit\Framework\TestCase;

final class BudgetGuardTest extends TestCase
{
    public function testMeasuredStreamCostAboveTheProfileCapRejectsDispatch(): void
    {
        $governor = $this->governor(ready: true);
        $jobId = Uuid::generate();
        $governor->allocateStream($jobId, '1080p', 30.0);
        $governor->recordStreamCost($jobId, 85.0);

        try {
            (new BudgetGuard($governor))->guardDispatch(Uuid::generate());
            self::fail('Expected the budget guard to reject dispatch.');
        } catch (StreamBudgetExhausted $rejection) {
            self::assertSame(1, $rejection->activeStreams);
            self::assertEqualsWithDelta(0.85, $rejection->budgetUsed, 0.000001);
            self::assertSame('mid_stream_guard', $rejection->requestedTier);
        }
    }

    public function testMeasuredStreamCostWithinTheProfileCapAllowsDispatch(): void
    {
        $governor = $this->governor(ready: true);
        self::assertSame(GovernorState::Active, $governor->getState());
        $jobId = Uuid::generate();
        $governor->allocateStream($jobId, '1080p', 95.0);
        $governor->recordStreamCost($jobId, 80.0);

        (new BudgetGuard($governor))->guardDispatch(Uuid::generate());
    }

    public function testLearningGovernorNeverGatesDispatch(): void
    {
        $governor = $this->governor(ready: false);
        self::assertSame(GovernorState::Learning, $governor->getState());
        $jobId = Uuid::generate();
        $governor->allocateStream($jobId, '1080p', 30.0);
        $governor->recordStreamCost($jobId, 99.0);

        (new BudgetGuard($governor))->guardDispatch(Uuid::generate());
    }

    private function governor(bool $ready): StreamGovernor
    {
        $model = new LearningModel();
        for ($i = 0; $ready && $i < LearningModel::MIN_SAMPLES; $i++) {
            $model->addSample(new UtilizationSample(
                cpuPercent: 50.0,
                encodeFps: 30.0,
                sourceHeight: 1080,
                sourceCodec: 'h264',
                hardwareAccelerated: false,
                targetBitrate: 5_000_000,
                qualityTier: '1080p',
                activeStreams: 1,
            ));
        }
        $governor = new StreamGovernor($model, new QualityLadderPort(new WorkerEncoderCapabilitiesSnapshotStore(sys_get_temp_dir() . '/baander-unreported-worker/worker-encoder-capabilities.json')), new InMemoryAlgorithmProfileStore());
        $governor->activate();

        return $governor;
    }
}
