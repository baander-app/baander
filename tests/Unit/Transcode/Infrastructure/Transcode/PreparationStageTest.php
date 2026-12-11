<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transcode\Infrastructure\Transcode;

use App\Shared\Domain\Model\Uuid;
use App\Tests\Support\PublishedPresentationFixture;
use App\Transcode\Application\DTO\DesiredTranscodeState;
use App\Transcode\Application\DTO\TranscodeRuntimeSnapshot;
use App\Transcode\Application\Port\TranscodeExecutionOwnershipPort;
use App\Transcode\Domain\Model\TranscodeJob;
use App\Transcode\Domain\Repository\TranscodeJobRepositoryInterface;
use App\Transcode\Domain\ValueObject\AudioProfile;
use App\Transcode\Domain\ValueObject\PresentationSelection;
use App\Transcode\Domain\ValueObject\QualityTier;
use App\Transcode\Infrastructure\Auth\HmacStreamAuthAdapter;
use App\Transcode\Infrastructure\DASH\DashManifestGenerator;
use App\Transcode\Infrastructure\HLS\ManifestGenerator;
use App\Transcode\Infrastructure\HLS\QualityLadderRenderer;
use App\Transcode\Infrastructure\Packaging\PublishedPresentationReader;
use App\Transcode\Infrastructure\Storage\SegmentFileResolver;
use App\Transcode\Infrastructure\Storage\TranscodeFileStorage;
use App\Transcode\Infrastructure\Transcode\TranscodeStreamingService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The preparation stage of the stream signing answer, derived from the runtime row and the primary
 * job record, which the worker resets when it spawns a generation and extends with every segment it
 * publishes.
 */
final class PreparationStageTest extends TestCase
{
    private string $root;
    private TranscodeJob $job;
    private TranscodeRuntimeSnapshot $runtime;
    private TranscodeStreamingService $service;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/baander-preparation-' . bin2hex(random_bytes(6));
        mkdir($this->root, 0700, true);
        $this->job = TranscodeJob::create(Uuid::generate(), QualityTier::p720(), $this->root, Uuid::generate());
        $ownership = $this->createStub(TranscodeExecutionOwnershipPort::class);
        $ownership->method('find')->willReturnCallback(fn (): TranscodeRuntimeSnapshot => $this->runtime);
        $ownership->method('findGroup')->willReturnCallback(fn (): array => [$this->job->getId()->toString() => $this->runtime]);
        $jobs = $this->createStub(TranscodeJobRepositoryInterface::class);
        $jobs->method('findByPublicId')->willReturnCallback(fn (): TranscodeJob => $this->job);
        $this->service = new TranscodeStreamingService(
            $jobs,
            new TranscodeFileStorage(new SegmentFileResolver($this->root)),
            new ManifestGenerator(),
            new DashManifestGenerator(),
            new QualityLadderRenderer(),
            new HmacStreamAuthAdapter('preparation-secret'),
            $ownership,
            new PublishedPresentationReader(),
        );
    }

    protected function tearDown(): void
    {
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($files as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->root);
    }

    public function testALiveExecutionThatHasPublishedNoSegmentOfItsGenerationIsStarting(): void
    {
        $this->spawn(3);
        $this->runtime = $this->runtime(generation: 3, outcome: 'accepted');

        self::assertSame(['ready' => false, 'preparationStage' => 'starting'], $this->state());
    }

    public function testAStartWhoseJobRecordHoldsSegmentsOfItsGenerationIsProducingBeforeItIsReady(): void
    {
        $this->spawn(3);
        $this->publishSegments(3, 2);
        $this->runtime = $this->runtime(generation: 3, outcome: 'accepted');

        self::assertSame(['ready' => false, 'preparationStage' => 'producing'], $this->state());
    }

    public function testAReadyRuntimeASeekMovedToANewGenerationIsProducingOnceThatGenerationHasSegments(): void
    {
        $this->spawn(4);
        $this->publishSegments(4, 1);
        // A seek raises the generation and clears the published directory; the outcome stays ready.
        $this->runtime = $this->runtime(generation: 4, outcome: 'ready', directory: null);

        self::assertSame(['ready' => false, 'preparationStage' => 'producing'], $this->state());
    }

    public function testAReadablePublicationThatNoLongerCoversTheCursorIsProducing(): void
    {
        $directory = $this->publish(3, segments: 2);
        // The job record is read before the runtime, so it can predate the segments the runtime
        // already reports ready: the readable publication alone decides.
        $this->spawn(3);
        $this->runtime = $this->runtime(generation: 3, outcome: 'ready', directory: $directory, position: 30.0);

        self::assertSame(['ready' => false, 'preparationStage' => 'producing'], $this->state());
    }

    public function testAPublicationThatCoversTheCursorIsReadyWithoutAStage(): void
    {
        $directory = $this->publish(3, segments: 2);
        $this->spawn(3);
        $this->publishSegments(3, 2);
        $this->runtime = $this->runtime(generation: 3, outcome: 'ready', directory: $directory, position: 3.0);

        self::assertSame(['ready' => true, 'preparationStage' => null], $this->state());
    }

    public function testSegmentsOfThePreviousGenerationDoNotCountAfterASeek(): void
    {
        $this->spawn(3);
        $this->publishSegments(3, 2);
        $this->runtime = $this->runtime(generation: 4, outcome: 'ready', directory: null, position: 300.0);

        self::assertSame('starting', $this->state()['preparationStage'], 'The record still names the previous generation.');

        $this->spawn(4);
        self::assertSame('starting', $this->state()['preparationStage'], 'The new generation has published nothing yet.');

        $this->publishSegments(4, 1);
        self::assertSame('producing', $this->state()['preparationStage']);
    }

    /** A dead worker, a released execution and a finished one a seek reactivated wait for a slot to be taken over. */
    #[DataProvider('nonTerminalOutcomes')]
    public function testANonTerminalExecutionWithoutALiveOwnerWaitsForAVideoSlot(string $outcome): void
    {
        $this->spawn(3);
        $this->publishSegments(3, 2);
        $this->runtime = $this->runtime(generation: 3, outcome: $outcome, live: false, directory: null);

        self::assertSame(['ready' => false, 'preparationStage' => 'awaiting_video_slot'], $this->state());
    }

    /** @return iterable<string, array{string}> */
    public static function nonTerminalOutcomes(): iterable
    {
        yield 'pending' => ['pending'];
        yield 'accepted' => ['accepted'];
        yield 'ready' => ['ready'];
    }

    #[DataProvider('terminalOutcomes')]
    public function testATerminalExecutionHasNoStage(string $outcome): void
    {
        $this->spawn(3);
        $this->runtime = $this->runtime(generation: 3, outcome: $outcome, live: false, directory: null);

        self::assertSame(['ready' => false, 'preparationStage' => null], $this->state());
    }

    /** @return iterable<string, array{string}> */
    public static function terminalOutcomes(): iterable
    {
        yield 'complete' => ['complete'];
        yield 'failed' => ['failed'];
        yield 'refused' => ['refused'];
        yield 'cancelled' => ['cancelled'];
    }

    public function testACopyVerifyingItsSourceIsStarting(): void
    {
        $this->job = TranscodeJob::createCopy(
            Uuid::generate(),
            $this->root,
            Uuid::generate(),
            new PresentationSelection('copy', 'source-hash', 0, 1, 'mp4'),
            1920,
            1080,
        );
        // Source verification runs after acceptance and before the generation is spawned.
        $this->runtime = $this->runtime(generation: 1, outcome: 'accepted');

        self::assertSame(['ready' => false, 'preparationStage' => 'starting'], $this->state());
    }

    /** @return array{ready: bool, preparationStage: ?string} */
    private function state(): array
    {
        $state = $this->service->getPlaybackState($this->job->getVideoId(), [$this->job->getPublicId()->toString()]);
        self::assertNotNull($state);

        return ['ready' => $state['ready'], 'preparationStage' => $state['preparationStage']];
    }

    /** The worker's write when it spawns a generation: the record names its directory and no segment. */
    private function spawn(int $generation): void
    {
        $state = $this->job->getState();
        $state->outputDirectory = $this->generationDirectory($generation);
        $state->segmentMap = [];
        $state->completedSegments = 0;
    }

    /** The worker's write for each segment it publishes. */
    private function publishSegments(int $generation, int $count): void
    {
        foreach (range(0, $count - 1) as $index) {
            $this->job->markSegmentCompleted(
                $index,
                $this->generationDirectory($generation) . sprintf('/track-0-seg-%05d.m4s', $index + 1),
                1024,
                6.0,
            );
        }
    }

    /** A growing publication of six-second segments in a ten-minute source. */
    private function publish(int $generation, int $segments): string
    {
        $directory = $this->generationDirectory($generation);
        mkdir($directory, 0700, true);
        file_put_contents($directory . '/generation.json', json_encode([
            'schemaVersion' => 2, 'generation' => $generation, 'videoCodec' => 'h264', 'videoEncoder' => 'libx264',
            'audioCodec' => 'aac', 'audioProfile' => AudioProfile::streamingStereo()->jsonSerialize(),
            'duration' => 600.0, 'startTime' => 0.0, 'nativeAvailabilityStartTime' => '2026-12-11T10:00:00Z',
        ], JSON_THROW_ON_ERROR));
        PublishedPresentationFixture::write($directory, $segments, audio: true, complete: false);

        return $directory;
    }

    private function generationDirectory(int $generation): string
    {
        return $this->root . '/' . $this->job->getVideoId() . '/' . $this->job->getQualityTierName()
            . '/job-' . $this->job->getId() . '/generation-' . $generation;
    }

    private function runtime(
        int $generation,
        string $outcome,
        bool $live = true,
        ?string $directory = null,
        float $position = 0.0,
    ): TranscodeRuntimeSnapshot {
        return new TranscodeRuntimeSnapshot(
            $this->job->getId(),
            Uuid::generate(),
            'request',
            new DesiredTranscodeState(AudioProfile::streamingStereo(), position: $position),
            1,
            1,
            $generation,
            $outcome,
            $directory,
            null,
            $live,
        );
    }
}
