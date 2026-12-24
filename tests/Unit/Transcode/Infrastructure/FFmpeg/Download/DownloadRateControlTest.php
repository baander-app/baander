<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transcode\Infrastructure\FFmpeg\Download;

use App\Transcode\Application\DTO\DownloadEncoder;
use App\Transcode\Application\DTO\DownloadRateMode;
use App\Transcode\Domain\ValueObject\ColorSpace;
use App\Transcode\Domain\ValueObject\HardwareAccelerator;
use App\Transcode\Domain\ValueObject\QualityTier;
use App\Transcode\Domain\ValueObject\VideoProbeResult;
use App\Transcode\Infrastructure\FFmpeg\Download\Chunk;
use App\Transcode\Infrastructure\FFmpeg\Download\ChunkPlan;
use App\Transcode\Infrastructure\FFmpeg\Download\ChunkRate;
use App\Transcode\Infrastructure\FFmpeg\Download\DownloadCommandBuilder;
use App\Transcode\Infrastructure\FFmpeg\Download\DownloadJoinError;
use App\Transcode\Infrastructure\FFmpeg\Download\DownloadJoinFailure;
use App\Transcode\Infrastructure\FFmpeg\Download\DownloadRateControl;
use App\Transcode\Infrastructure\FFmpeg\Download\DownloadVideo;
use App\Transcode\Infrastructure\FFmpeg\Download\QualityLevels;
use App\Transcode\Infrastructure\FFmpeg\Download\SourcePicture;
use App\Transcode\Infrastructure\FFmpeg\VideoSourceInput;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DownloadRateControlTest extends TestCase
{
    private const int CHUNK_FRAMES = 2880;

    private const int TARGET_BYTES = 30_000_000;

    /**
     * 30 MB less the 1% margin, the audio file, the cover and ten bytes for each of the 14,400
     * video frames, the audio track's interleaved runs, which are fewer than its 28,125 frames.
     */
    private const int VIDEO_BUDGET = 30_000_000 - 300_000 - 4_800_000 - 200_000 - 144_000;

    public function testTheVideoBudgetIsTheTargetLessTheMarginAudioOtherTracksAndTheIndex(): void
    {
        $size = self::control(DownloadRateMode::Size, self::TARGET_BYTES);
        $bitrate = self::control(DownloadRateMode::Bitrate, 400_000);

        self::assertSame(self::TARGET_BYTES, $size->targetBytes());
        self::assertSame(self::VIDEO_BUDGET, $size->videoBudget());
        self::assertSame(self::TARGET_BYTES, $bitrate->targetBytes(), '400 kbit/s over 600 s is 30 MB.');
        self::assertSame(self::VIDEO_BUDGET, $bitrate->videoBudget());
    }

    public function testEachFurtherAudioTrackAddsItsInterleavedRunsToTheIndex(): void
    {
        $control = self::control(DownloadRateMode::Size, self::TARGET_BYTES, audio: [
            ['bytes' => 4_800_000, 'frames' => 28_125],
            ['bytes' => 2_400_000, 'frames' => 9_000],
        ]);

        self::assertSame(self::VIDEO_BUDGET - 2_400_000 - 90_000, $control->videoBudget(), 'A track of fewer frames than the video interleaves once per audio frame.');
    }

    public function testChunksShareTheVideoBudgetByDuration(): void
    {
        $control = self::control(DownloadRateMode::Size, self::TARGET_BYTES);
        $chunks = self::plan()->chunks;

        $rate = $control->chunkRate($chunks[0], $chunks, 0);

        self::assertSame(DownloadRateMode::Size, $rate->mode);
        self::assertSame(self::rate(self::VIDEO_BUDGET * 8 / 600), $rate->bitrate);
    }

    public function testAChunkThatOvershotLowersTheRemainingChunksSoThatThePlansTotalHolds(): void
    {
        $control = self::control(DownloadRateMode::Size, self::TARGET_BYTES);
        $chunks = self::plan()->chunks;
        $first = $control->chunkRate($chunks[0], $chunks, 0);
        $spent = (int) round(self::bytes($first, $chunks[0]) * 1.1);

        $remaining = array_slice($chunks, 1);
        $rates = array_map(static fn (Chunk $chunk): ChunkRate => $control->chunkRate($chunk, $remaining, $spent), $remaining);

        self::assertLessThan($first->bitrate, $rates[0]->bitrate);
        $bitrates = array_map(static fn (ChunkRate $rate): ?int => $rate->bitrate, $rates);
        self::assertCount(1, array_unique($bitrates));
        $planned = $spent + array_sum(array_map(self::bytes(...), $rates, $remaining));
        self::assertEqualsWithDelta(self::VIDEO_BUDGET, $planned, 4 * 15, 'Each rate is rounded to the bit per second, and each chunk\'s bytes here down to the byte.');
    }

    public function testAnUndershootRaisesTheRemainingChunks(): void
    {
        $control = self::control(DownloadRateMode::Bitrate, 400_000);
        $chunks = self::plan()->chunks;
        $first = $control->chunkRate($chunks[0], $chunks, 0);

        $second = $control->chunkRate($chunks[1], array_slice($chunks, 1), (int) (self::bytes($first, $chunks[0]) * 0.8));

        self::assertSame(DownloadRateMode::Bitrate, $second->mode);
        self::assertGreaterThan($first->bitrate, $second->bitrate);
    }

    public function testAChunksRateFollowsTheSquareRootOfItsSourcesRate(): void
    {
        $plan = self::plan([9_000_000, 1_000_000, 4_000_000, 4_000_000, 4_000_000]);
        $control = self::control(DownloadRateMode::Size, self::TARGET_BYTES, plan: $plan);

        [$hard, $easy, $plain] = array_map(static fn (Chunk $chunk): ?int => $control->chunkRate($chunk, $plan->chunks, 0)->bitrate, array_slice($plan->chunks, 0, 3));

        self::assertSame(self::rate(self::VIDEO_BUDGET * 8 / 600 * 1.5), $hard, 'Weights 3, 1, 2, 2 and 2 average 2.');
        self::assertSame(self::rate(self::VIDEO_BUDGET * 8 / 600 * 0.5), $easy);
        self::assertSame(self::rate(self::VIDEO_BUDGET * 8 / 600), $plain);
    }

    public function testAPlanWithoutEveryChunksSourceBytesWeighsDurations(): void
    {
        $plan = self::plan([9_000_000, 0, 4_000_000, 4_000_000, 4_000_000]);

        $rate = self::control(DownloadRateMode::Size, self::TARGET_BYTES, plan: $plan)->chunkRate($plan->chunks[0], $plan->chunks, 0);

        self::assertSame(self::rate(self::VIDEO_BUDGET * 8 / 600), $rate->bitrate);
    }

    public function testAChunksRateStaysBetweenTheFloorAndTheCeilingTheDeclaredPeakHolds(): void
    {
        $plan = self::plan([400_000_000, 1_000_000, 1_000_000, 1_000_000, 1_000_000]);
        $control = self::control(DownloadRateMode::Size, self::TARGET_BYTES, plan: $plan);
        $chunks = $plan->chunks;

        $ceiling = $control->chunkRate($chunks[0], $chunks, 0);
        $floor = $control->chunkRate($chunks[4], [$chunks[4]], self::VIDEO_BUDGET);

        self::assertSame(800_000, $ceiling->bitrate, 'Twice the file\'s average rate of 400 kbit/s.');
        self::assertSame(1_200_000, $control->peakBitrate(), 'The ceiling\'s peak, one and a half times it.');
        self::assertSame($control->peakBitrate(), (int) $ceiling->averageOptions()[3]);
        self::assertSame(self::rate(self::VIDEO_BUDGET * 8 / 600 / 4), $floor->bitrate, 'A quarter of the video\'s average rate.');
    }

    public function testAFileWithinTwoPercentOfItsTargetIsKept(): void
    {
        $control = self::control(DownloadRateMode::Size, self::TARGET_BYTES);

        self::assertNull($control->retryRate(ChunkRate::average(DownloadRateMode::Size, 300_000), 4_500_000, 30_600_000, 0));
    }

    public function testALastChunkThatLeavesTheFileThreePercentOverIsEncodedAgainLower(): void
    {
        $control = self::control(DownloadRateMode::Size, self::TARGET_BYTES);
        $previous = ChunkRate::average(DownloadRateMode::Size, 300_000);

        $retry = $control->retryRate($previous, 4_500_000, 30_900_000, 0);

        // The chunk must shed the 1.2 MB the file holds over its target less the margin, from 4.5 MB,
        // at the rate that gave it 4.5 MB scaled down by the same share.
        self::assertEquals(ChunkRate::average(DownloadRateMode::Size, 220_000), $retry);
    }

    public function testAFileStillOverAfterTwoRetriesFailsWithTargetExceeded(): void
    {
        $control = self::control(DownloadRateMode::Size, self::TARGET_BYTES);
        $previous = ChunkRate::average(DownloadRateMode::Size, 220_000);
        self::assertNotNull($control->retryRate($previous, 3_500_000, 30_700_000, 1));

        $this->expectExceptionObject(new DownloadJoinFailure(
            DownloadJoinError::TargetExceeded,
            'the file holds 30700000 bytes after 2 retries of its last chunk, more than 2% over its target of 30000000 bytes',
        ));
        $control->retryRate($previous, 3_500_000, 30_700_000, 2);
    }

    public function testAFileTheLastChunkCannotBringUnderItsTargetFailsAtOnce(): void
    {
        $control = self::control(DownloadRateMode::Size, self::TARGET_BYTES);

        $this->expectExceptionObject(new DownloadJoinFailure(
            DownloadJoinError::TargetExceeded,
            'the file holds 36000000 bytes, over its target of 30000000 bytes by more than its last chunk\'s 4500000',
        ));
        $control->retryRate(ChunkRate::average(DownloadRateMode::Size, 300_000), 4_500_000, 36_000_000, 0);
    }

    /** @return iterable<string, array{int, int, int, ?int}> the last chunk's rate, the file's bytes, the retries made and the new rate */
    public static function bitrateFiles(): iterable
    {
        yield 'within five percent' => [300_000, 31_000_000, 0, null];
        yield 'under: the last chunk takes the 1.4 MB up to the target less the margin' => [300_000, 28_300_000, 0, 393_333];
        yield 'over: the last chunk sheds 2.1 MB' => [300_000, 31_800_000, 0, 160_000];
        yield 'far under: the ceiling bounds the rate' => [300_000, 20_000_000, 0, 800_000];
        yield 'far under with the last chunk at the ceiling' => [800_000, 20_000_000, 1, null];
        yield 'over by more than the last chunk holds' => [300_000, 36_000_000, 0, null];
        yield 'still under after two retries' => [393_333, 28_300_000, 2, null];
    }

    #[DataProvider('bitrateFiles')]
    public function testABitrateFileMoreThanFivePercentOffItsAverageEncodesItsLastChunkAgain(int $previous, int $fileBytes, int $retries, ?int $expected): void
    {
        $control = self::control(DownloadRateMode::Bitrate, 400_000);

        self::assertSame($expected, $control->retryRate(ChunkRate::average(DownloadRateMode::Bitrate, $previous), 4_500_000, $fileBytes, $retries)?->bitrate);
    }

    public function testTheQualityModeHasNoBudget(): void
    {
        $this->expectException(InvalidArgumentException::class);
        self::control(DownloadRateMode::Quality, 3);
    }

    public function testEachMeasuredEncodersValueFallsWithEachLevel(): void
    {
        $scales = ['libx264' => 51.0, 'libx265' => 51.0, 'libsvtav1' => 63.0, 'libvvenc' => 63.0, 'h264_vaapi' => 51.0, 'av1_vaapi' => 255.0];
        $levels = [QualityLevels::LOWEST, QualityLevels::LOW, QualityLevels::STANDARD, QualityLevels::HIGH, QualityLevels::HIGHEST];
        foreach ($scales as $name => $highest) {
            $control = str_ends_with($name, '_vaapi') ? 'cqp' : ($name === 'libvvenc' ? 'qp' : 'crf');
            $video = self::video(self::encoder($name, [8 => ['quality' => $control]]));
            $values = array_map(static fn (int $level): float => QualityLevels::rate($video, $level)->quality, $levels);

            $steps = array_map(static fn (float $value, float $next): float => $value - $next, array_slice($values, 0, -1), array_slice($values, 1));
            self::assertGreaterThan(0.0, min($steps), $name . '\'s value falls, and its quality rises, with each level.');
            self::assertGreaterThan(0.0, $values[4], $name . '\'s highest level is not lossless.');
            self::assertLessThan($highest, $values[0], $name . '\'s lowest level lies on its scale.');
        }
        self::assertSame(23.0, QualityLevels::rate(self::video(self::encoder('libx264')), QualityLevels::STANDARD)->quality, 'The standard level is libx264\'s default.');
    }

    public function testQvbrCapsAQualityLevelAtThePeakOfTheLevelTheFramePins(): void
    {
        $video = self::video(self::encoder('h264_vaapi', [8 => ['quality' => 'qvbr']]));

        $rate = QualityLevels::rate($video, QualityLevels::HIGH);

        self::assertSame((float) QualityLevels::value('h264_vaapi', QualityLevels::HIGH), $rate->quality);
        self::assertSame(16_666_666, $rate->bitrate, 'H.264 level 4.0 holds 1080p at 24 fps and allows High profile a 25 Mbit/s peak.');
        self::assertSame('24999999', $rate->averageOptions()[3]);
    }

    public function testALevelOutsideTheFiveOrAnEncoderWithoutAQualityModeIsRefused(): void
    {
        $refusals = [
            'level 0' => static fn () => QualityLevels::rate(self::video(self::encoder('libx264')), 0),
            'level 6' => static fn () => QualityLevels::rate(self::video(self::encoder('libx264')), 6),
            'no quality control' => static fn () => QualityLevels::rate(self::video(self::encoder('h264_vaapi', [8 => ['bitrate' => 'vbr']])), 3),
        ];
        foreach ($refusals as $case => $refusal) {
            try {
                $refusal();
                self::fail('Quality levels accepted ' . $case);
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testSvtAv1GetsNoPeakRateInAnyMode(): void
    {
        $video = self::video(self::encoder('libsvtav1'));
        $control = self::control(DownloadRateMode::Size, self::TARGET_BYTES);
        $chunks = self::plan()->chunks;
        $rates = [
            QualityLevels::rate($video, QualityLevels::STANDARD),
            self::control(DownloadRateMode::Bitrate, 400_000)->chunkRate($chunks[0], $chunks, 0),
            $control->chunkRate($chunks[0], $chunks, 0),
            $control->retryRate(ChunkRate::average(DownloadRateMode::Size, 300_000), 4_500_000, 30_900_000, 0) ?? self::fail('No retry.'),
        ];

        foreach ($rates as $rate) {
            $command = self::chunk($video, $rate);
            self::assertNotContains('-maxrate', $command, $rate->mode->value);
            self::assertNotContains('-bufsize', $command, $rate->mode->value);
        }
    }

    public function testADownloadEncodesAtItsChunksRateWithoutTheHardwareBitrateMultiplier(): void
    {
        $vbr = [8 => ['bitrate' => 'vbr', 'size' => 'vbr']];
        $chunks = self::plan()->chunks;
        $rate = self::control(DownloadRateMode::Bitrate, 400_000)->chunkRate($chunks[0], $chunks, 0);
        $bitrate = (string) $rate->bitrate;

        foreach (['libx264' => [8 => ['bitrate' => 'vbr']], 'libx265' => $vbr, 'h264_vaapi' => $vbr, 'av1_vaapi' => $vbr] as $name => $controls) {
            $command = self::chunk(self::video(self::encoder($name, $controls)), $rate);

            self::assertSame($bitrate, $command[array_search('-b:v', $command, true) + 1], $name);
            self::assertSame((string) $rate->peak(), $command[array_search('-maxrate', $command, true) + 1], $name);
        }
    }

    /**
     * @param list<array{bytes: int, frames: int}> $audio
     * @param ?ChunkPlan $plan five chunks of unmeasured source bytes unless given
     */
    private static function control(
        DownloadRateMode $mode,
        int $target,
        array $audio = [['bytes' => 4_800_000, 'frames' => 28_125]],
        ?ChunkPlan $plan = null,
    ): DownloadRateControl {
        return new DownloadRateControl($mode, $target, $plan ?? self::plan(), 24.0, $audio, 200_000);
    }

    /** @param array{int, int, int, int, int} $sourceBytes by chunk */
    private static function plan(array $sourceBytes = [0, 0, 0, 0, 0]): ChunkPlan
    {
        return new ChunkPlan(array_map(static fn (int $index): Chunk => new Chunk($index, $index * 120_000_000, self::CHUNK_FRAMES, 120_000_000, sourceBytes: $sourceBytes[$index]), range(0, 4)));
    }

    private static function rate(float $bitsPerSecond): int
    {
        return (int) round($bitsPerSecond);
    }

    private static function bytes(ChunkRate $rate, Chunk $chunk): int
    {
        return intdiv(($rate->bitrate ?? 0) * $chunk->frames, 8 * 24);
    }

    /** @param array<int, array<string, string>> $controls */
    private static function encoder(string $name, array $controls = [8 => ['quality' => 'crf', 'bitrate' => 'vbr', 'size' => 'vbr']]): DownloadEncoder
    {
        $codec = match (true) {
            str_contains($name, '264') => 'h264',
            str_contains($name, 'av1') => 'av1',
            str_contains($name, 'vvenc') => 'vvc',
            default => 'hevc',
        };
        $accelerator = str_ends_with($name, '_vaapi') ? HardwareAccelerator::Vaapi : HardwareAccelerator::None;

        return new DownloadEncoder($name, $codec, $accelerator, $accelerator === HardwareAccelerator::Vaapi ? '/dev/dri/renderD128' : '', $controls);
    }

    private static function video(DownloadEncoder $encoder): DownloadVideo
    {
        $probe = new VideoProbeResult(
            duration: 600.0,
            width: 1920,
            height: 1080,
            framerate: 24.0,
            colorSpace: ColorSpace::bt709(),
            colorRange: 'tv',
            pixFmt: 'yuv420p',
            videoBitrate: 0,
            videoCodec: 'h264',
            audioChannels: 2,
            audioCodec: 'aac',
            audioSampleRate: 48_000,
            isInterlaced: false,
        );

        return new DownloadVideo(VideoSourceInput::file('/media/movies/Heat.mkv'), $probe, new SourcePicture(), $encoder, 8, false, QualityTier::p1080());
    }

    /** @return non-empty-list<string> */
    private static function chunk(DownloadVideo $video, ChunkRate $rate): array
    {
        return new DownloadCommandBuilder()->chunk($video, new Chunk(0, 0, self::CHUNK_FRAMES, 120_000_000), $rate, '/srv/baander/downloads/work/chunk-00000.mp4.part', 1);
    }
}
