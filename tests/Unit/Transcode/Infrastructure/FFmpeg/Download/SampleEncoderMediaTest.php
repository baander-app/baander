<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transcode\Infrastructure\FFmpeg\Download;

use App\Transcode\Application\DTO\OfflineEncodeStage;
use App\Transcode\Application\DTO\VmafModel;
use App\Transcode\Application\Port\OfflineEncodeMonitorInterface;
use App\Transcode\Infrastructure\FFmpeg\Download\ChunkRate;
use App\Transcode\Infrastructure\FFmpeg\Download\DownloadCommandBuilder;
use App\Transcode\Infrastructure\FFmpeg\Download\DownloadVideo;
use App\Transcode\Infrastructure\FFmpeg\Download\OfflineMuxer;
use App\Transcode\Infrastructure\FFmpeg\Download\SampleEncoder;
use App\Transcode\Infrastructure\FFmpeg\Download\SampleMeasurement;
use App\Transcode\Infrastructure\FFmpeg\Download\SourceVideoBytes;
use App\Transcode\Infrastructure\FFmpeg\Download\VmafScorer;
use PHPUnit\Framework\TestCase;

/**
 * Measures a generated one-minute title, which its 15 samples cover whole, so the ratio estimate
 * comes close to the encode of the whole title at the same settings.
 */
final class SampleEncoderMediaTest extends TestCase
{
    use DownloadMedia;

    public function testTheRatioEstimateOfATitleSampledWholeComesCloseToItsEncode(): void
    {
        $video = $this->video($this->source(), 'libx264');

        $measured = $this->measure($video, $this->monitor());

        self::assertInstanceOf(SampleMeasurement::class, $measured);
        self::assertSame(15, $measured->samples);
        self::assertSame(60 * 24, $measured->frames);
        self::assertEqualsWithDelta(60.0, $measured->seconds, 0.01);
        self::assertCount(15 * 20, $measured->scores, 'Every fifth frame of each 4-second sample is scored.');
        self::assertGreaterThan(80.0, $measured->meanScore());
        self::assertLessThanOrEqual($measured->meanScore(), $measured->lowScore());
        $whole = $this->encode($video)->closedBytes(new DownloadCommandBuilder()->parameterHash($video));
        self::assertEqualsWithDelta(1.0, $measured->videoBytes / $whole, 0.1, sprintf('Predicted %d bytes, encoded %d.', $measured->videoBytes, $whole));
    }

    public function testAStoppedMeasurementKeepsItsFinishedSamplesAndTheResumeMeasuresOnlyTheRest(): void
    {
        $video = $this->video($this->source(), 'libx264');
        $stopping = $this->monitor(stopAtPercent: 33);

        self::assertNull($this->measure($video, $stopping));

        $records = json_decode((string) file_get_contents($this->work . '/samples/samples.json'), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame([0, 1, 2, 3, 4], array_keys($records['samples']), 'The five samples finished before the stop are kept.');
        $records['samples'][0]['scores'] = [42.0];
        file_put_contents($this->work . '/samples/samples.json', json_encode($records, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));

        $resumed = $this->measure($video, $this->monitor());

        self::assertNotNull($resumed);
        self::assertSame(15, $resumed->samples);
        self::assertContains(42.0, $resumed->scores, 'The resume did not measure the kept sample again.');
        self::assertCount(1 + 14 * 20, $resumed->scores);
    }

    private function measure(DownloadVideo $video, OfflineEncodeMonitorInterface $monitor): ?SampleMeasurement
    {
        $encoder = new SampleEncoder(new SourceVideoBytes(), new DownloadCommandBuilder(), new OfflineMuxer(), new VmafScorer());

        return $encoder->measure($video, 'sha256:one-minute', ChunkRate::quality(23.0), VmafModel::Desktop, $this->work . '/samples', $monitor, 1);
    }

    /** A monitor that goes on until the sampling progress reaches the percentage. */
    private function monitor(?int $stopAtPercent = null): OfflineEncodeMonitorInterface
    {
        return new class ($stopAtPercent) implements OfflineEncodeMonitorInterface {
            private int $percent = 0;
            private bool $stopped = false;

            public function __construct(private readonly ?int $stopAtPercent)
            {
            }

            public function proceed(): bool
            {
                $this->stopped = $this->stopped || ($this->stopAtPercent !== null && $this->percent >= $this->stopAtPercent);

                return !$this->stopped;
            }

            public function encoderChosen(string $encoder, string $ffmpegBuild): void
            {
            }

            public function progress(OfflineEncodeStage $stage, int $percent): void
            {
                TestCase::assertSame(OfflineEncodeStage::Sampling, $stage);
                $this->percent = $percent;
            }
        };
    }

    /** One minute of 320x180 at 24 fps with a keyframe every 2 s and moving grain. */
    private function source(): string
    {
        $path = $this->work . '/source.mkv';
        self::ffmpeg([
            '-f', 'lavfi', '-i', 'testsrc2=s=320x180:r=24:d=60,noise=alls=10:allf=t',
            '-c:v', 'libx264', '-preset', 'veryfast', '-crf', '16', '-g', '48', '-keyint_min', '48', '-sc_threshold', '0', '-pix_fmt', 'yuv420p', $path,
        ]);

        return $path;
    }
}
