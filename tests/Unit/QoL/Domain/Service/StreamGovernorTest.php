<?php

declare(strict_types=1);

namespace App\Tests\Unit\QoL\Domain\Service;

use App\QoL\Domain\Exception\StreamBudgetExhausted;
use App\QoL\Domain\Model\GovernorState;
use App\Tests\Fixtures\QoL\InMemoryAlgorithmProfileStore;
use App\QoL\Domain\Service\LearningModel;
use App\QoL\Domain\Service\StreamGovernor;
use App\QoL\Domain\ValueObject\AlgorithmProfile;
use App\QoL\Domain\ValueObject\UtilizationSample;
use App\Shared\Domain\Model\Uuid;
use App\QoL\Domain\Port\QualityLadderPortInterface;
use App\Transcode\Infrastructure\FFmpeg\WorkerEncoderCapabilitiesSnapshotStore;
use App\Transcode\Infrastructure\Transcode\QualityLadderPort;
use PHPUnit\Framework\TestCase;

class StreamGovernorTest extends TestCase
{
    public function testQualifiedTiersIgnoreActiveStreamsAndRespectFullProfileBudget(): void
    {
        $governor = new StreamGovernor($this->createReadyModel(), $this->qualityLadderPort(), new InMemoryAlgorithmProfileStore());
        $governor->activate();
        $before = $governor->getQualifiedTiers();
        self::assertContains('1080p', $before);
        $governor->allocateStream(new Uuid(), '1080p', 79.0);
        self::assertSame($before, $governor->getQualifiedTiers());
        self::assertNotContains('1080p', $governor->getAllowedTiers());
        $governor->recordSample(new UtilizationSample(
            cpuPercent: 95.0,
            encodeFps: 30.0,
            sourceHeight: 2160,
            sourceCodec: 'hevc',
            hardwareAccelerated: false,
            targetBitrate: 20_000_000,
            qualityTier: '4K',
            activeStreams: 1,
        ));
        self::assertNotContains('4K', $governor->getQualifiedTiers());
    }

    public function testQualifiedTiersRemainPermissiveDuringLearning(): void
    {
        self::assertSame($this->qualityLadderPort()->defaultTierNames(), $this->createGovernor()->getQualifiedTiers());
    }

    public function testInitialStateIsLearning(): void
    {
        $governor = $this->createGovernor();

        $this->assertSame(GovernorState::Learning, $governor->getState());
    }

    public function testDefaultProfileIsBalanced(): void
    {
        $governor = $this->createGovernor();

        $this->assertSame(AlgorithmProfile::Balanced, $governor->getProfile());
    }

    public function testLearningStateAllowsAllTiers(): void
    {
        $governor = $this->createGovernor();

        // Never throws, always returns requested tier during Learning
        $this->assertSame('4K', $governor->evaluateBudget(2160, 20_000_000, false, '4K'));
        $this->assertSame('1080p', $governor->evaluateBudget(1080, 5_000_000, false, '1080p'));
    }

    public function testLearningStateGetAllowedTiersReturnsAll(): void
    {
        $governor = $this->createGovernor();

        $this->assertSame($this->qualityLadderPort()->defaultTierNames(), $governor->getAllowedTiers());
    }

    public function testAllocateStreamTracksActiveStreams(): void
    {
        $governor = $this->createGovernor();
        $jobId = new Uuid();

        $governor->allocateStream($jobId, '1080p', 30.0);

        $this->assertSame(1, $governor->getActiveStreamCount());
        $streams = $governor->getActiveStreams();
        $this->assertSame('1080p', $streams[0]->qualityTier);
    }

    public function testReleaseStreamRemovesFromActiveSet(): void
    {
        $governor = $this->createGovernor();
        $jobId = new Uuid();

        $governor->allocateStream($jobId, '1080p', 30.0);
        $this->assertSame(1, $governor->getActiveStreamCount());

        $governor->releaseStream($jobId);
        $this->assertSame(0, $governor->getActiveStreamCount());
    }

    public function testActivateTransitionsToActiveWhenModelReady(): void
    {
        $model = $this->createReadyModel();
        $governor = new StreamGovernor($model, $this->qualityLadderPort(), new InMemoryAlgorithmProfileStore());

        $this->assertSame(GovernorState::Learning, $governor->getState());

        $governor->activate();

        $this->assertSame(GovernorState::Active, $governor->getState());
    }

    public function testActivateDoesNotTransitionWhenModelNotReady(): void
    {
        $governor = $this->createGovernor();

        $governor->activate();

        $this->assertSame(GovernorState::Learning, $governor->getState());
    }

    public function testActiveStateAllowsRequestedTierWhenBudgetAvailable(): void
    {
        // Coefficients: predict ≈ 5 + 40*(bitrate/20M), low cost everywhere
        $governor = $this->createActiveGovernor(coefficients: [5.0, 0.0, 1.0]);

        // Balanced cap = 80, no active streams, remaining = 80
        // predict(1080, 5M, false) = 5 + 0 + 1*0.25 = 5.25 → well within budget
        $this->assertSame('1080p', $governor->evaluateBudget(1080, 5_000_000, false, '1080p'));
    }

    public function testActiveStateWalksDownToCheaperTier(): void
    {
        // Coefficients: predict ≈ 75 + 20*(bitrate/20M)
        // 4K (20M):   75 + 20*1.0  = 95 → rejected (> 80)
        // 1440p (10M): 75 + 20*0.5  = 85 → rejected (> 80)
        // 1080p (5M):  75 + 20*0.25 = 80 → fits (<= 80)
        $governor = $this->createActiveGovernor(coefficients: [75.0, 0.0, 20.0]);

        $allowed = $governor->evaluateBudget(1080, 20_000_000, false, '4K');

        $this->assertSame('1080p', $allowed);
    }

    public function testActiveStateThrowsWhenNoTierFits(): void
    {
        // Same coefficients as walk-down test, but Conservative cap = 70
        // Even 1080p (80) > 70 → all tiers rejected
        $governor = $this->createActiveGovernor(
            coefficients: [75.0, 0.0, 20.0],
            profile: AlgorithmProfile::Conservative,
        );

        $this->expectException(StreamBudgetExhausted::class);
        $this->expectExceptionMessage('Stream budget exhausted');

        $governor->evaluateBudget(1080, 800_000, false, '360p');
    }

    public function testStreamBudgetExhaustedCarriesContextData(): void
    {
        $governor = $this->createActiveGovernor(
            coefficients: [75.0, 0.0, 20.0],
            profile: AlgorithmProfile::Conservative,
        );
        $jobId = new Uuid();
        $governor->allocateStream($jobId, '4K', 60.0);

        try {
            $governor->evaluateBudget(1080, 800_000, false, '360p');
            $this->fail('Expected StreamBudgetExhausted');
        } catch (StreamBudgetExhausted $e) {
            $this->assertSame(1, $e->activeStreams);
            $this->assertGreaterThan(0.0, $e->budgetUsed);
            $this->assertSame('360p', $e->requestedTier);
        }
    }

    public function testObservedLoadUsesEachStreamsMeasuredCostOnceReported(): void
    {
        $governor = $this->createGovernor();
        $measured = new Uuid();
        $governor->allocateStream($measured, '1080p', 30.0);
        $governor->allocateStream(new Uuid(), '720p', 20.0);

        self::assertEqualsWithDelta(50.0, $governor->observedLoad(), 0.000001);

        $governor->recordStreamCost($measured, 12.5);
        self::assertEqualsWithDelta(32.5, $governor->observedLoad(), 0.000001);

        $governor->releaseStream($measured);
        $governor->recordStreamCost($measured, 90.0);
        self::assertEqualsWithDelta(20.0, $governor->observedLoad(), 0.000001);
        self::assertSame(1, $governor->getActiveStreamCount());
    }

    public function testSetProfileChangesBudgetCap(): void
    {
        $governor = $this->createGovernor();

        $governor->setProfile(AlgorithmProfile::Aggressive);

        $this->assertSame(AlgorithmProfile::Aggressive, $governor->getProfile());
        $this->assertSame(0.90, $governor->getProfile()->budgetCap());
    }

    public function testResetLearningReturnsToLearningState(): void
    {
        $model = $this->createReadyModel();
        $governor = new StreamGovernor($model, $this->qualityLadderPort(), new InMemoryAlgorithmProfileStore());
        $governor->activate();
        $governor->allocateStream(new Uuid(), '1080p', 30.0);

        $this->assertSame(GovernorState::Active, $governor->getState());
        $this->assertSame(1, $governor->getActiveStreamCount());

        $governor->resetLearning();

        $this->assertSame(GovernorState::Learning, $governor->getState());
        $this->assertSame(0, $governor->getActiveStreamCount());
        $this->assertFalse($governor->getModel()->isReady());
    }

    public function testExportStateAndImportStateRoundTripLearningWithoutProfileOrStreams(): void
    {
        $model = $this->createReadyModel();
        $governor = new StreamGovernor($model, $this->qualityLadderPort(), new InMemoryAlgorithmProfileStore());
        $governor->activate();
        $governor->setProfile(AlgorithmProfile::Aggressive);
        $governor->allocateStream(Uuid::fromString('a0eebc99-9c0b-4ef8-bb6d-6bb9bd380a11'), '4K', 55.0);

        $exported = $governor->exportState();

        $newGovernor = new StreamGovernor(new LearningModel(), $this->qualityLadderPort(), new InMemoryAlgorithmProfileStore());
        $newGovernor->importState($exported + ['profile' => 'conservative', 'active_streams' => [[
            'job_id' => 'a0eebc99-9c0b-4ef8-bb6d-6bb9bd380a11',
            'quality_tier' => '4K',
            'predicted_cost' => 55.0,
        ]]]);

        $this->assertSame(['state', 'model'], array_keys($exported));
        $this->assertSame(GovernorState::Active->value, $exported['state']);
        $this->assertSame(GovernorState::Active, $newGovernor->getState());
        $this->assertSame(LearningModel::MIN_SAMPLES, $newGovernor->getModel()->sampleCount());
        $this->assertSame(AlgorithmProfile::Balanced, $newGovernor->getProfile());
        $this->assertSame(0, $newGovernor->getActiveStreamCount());
    }

    public function testProfileIsReadFromAndWrittenToTheProfileStore(): void
    {
        $store = new InMemoryAlgorithmProfileStore();
        $first = new StreamGovernor(new LearningModel(), $this->qualityLadderPort(), $store);
        $second = new StreamGovernor(new LearningModel(), $this->qualityLadderPort(), $store);

        $first->setProfile(AlgorithmProfile::Aggressive);

        $this->assertSame(AlgorithmProfile::Aggressive, $store->get());
        $this->assertSame(AlgorithmProfile::Aggressive, $second->getProfile());
    }

    // --- Helpers ---

    private function createGovernor(): StreamGovernor
    {
        return new StreamGovernor(new LearningModel(), $this->qualityLadderPort(), new InMemoryAlgorithmProfileStore());
    }

    private function qualityLadderPort(): QualityLadderPortInterface
    {
        return new QualityLadderPort(new WorkerEncoderCapabilitiesSnapshotStore(sys_get_temp_dir() . '/baander-unreported-worker/worker-encoder-capabilities.json'));
    }

    /**
     * Create a LearningModel with MIN_SAMPLES dummy samples so isReady() returns true.
     */
    private function createReadyModel(): LearningModel
    {
        $model = new LearningModel();

        for ($i = 0; $i < LearningModel::MIN_SAMPLES; $i++) {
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

        return $model;
    }

    /**
     * Create an Active governor with deterministic software coefficients for predictable
     * predict() output. Coefficients: [intercept, heightCoef, bitrateCoef].
     *
     * @param array{float, float, float} $coefficients
     */
    private function createActiveGovernor(
        array $coefficients,
        AlgorithmProfile $profile = AlgorithmProfile::Balanced,
    ): StreamGovernor {
        $model = $this->createReadyModel();

        // Override coefficients for deterministic predict() behavior while keeping 50 samples
        $model->restoreState([
            'samples' => $model->getState()['samples'],
            'coefficients' => ['software' => $coefficients, 'hardware' => null],
        ]);

        $governor = new StreamGovernor($model, $this->qualityLadderPort(), new InMemoryAlgorithmProfileStore());
        $governor->setProfile($profile);
        $governor->activate();

        return $governor;
    }
}
