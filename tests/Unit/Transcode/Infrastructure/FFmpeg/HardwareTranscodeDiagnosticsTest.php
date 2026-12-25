<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transcode\Infrastructure\FFmpeg;

use App\Tests\Support\StubAacImplementationProbe;
use App\Transcode\Application\DTO\HardwareTranscodeDiagnosticsReport;
use App\Transcode\Domain\ValueObject\EncoderProfile;
use App\Transcode\Infrastructure\FFmpeg\HardwareTranscodeDiagnostics;
use App\Transcode\Infrastructure\FFmpeg\WorkerEncoderCapabilitiesSnapshotStore;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class HardwareTranscodeDiagnosticsTest extends TestCase
{
    public function testSoftwareReportPreservesUnscaledSampleBitratesAndFlags(): void
    {
        $report = $this->inspectPublishedProfile(EncoderProfile::software(), 1.25);

        self::assertFalse($report->isHardware);
        self::assertSame('none', $report->accelerator);
        self::assertSame('libx265', $report->encoder);
        self::assertSame(1.0, $report->streamRateFactor);
        self::assertSame(1.25, $report->bitrateMultiplier);
        self::assertSame('not measured (software encoder)', $report->maxEncodeFrame);
        self::assertSame('12K', $report->largestTier);
        self::assertSame('', $report->hwaccelFlags);
        self::assertSame('', $report->decoderFlags);
        self::assertSame([], $report->sourceDecoders);
        self::assertSame(['720p', '1080p', '4K'], array_keys($report->sampleCommands));
        self::assertStringStartsWith('/usr/bin/ffmpeg -y -format_whitelist mov,matroska,avi,asf -protocol_whitelist file -i source.mkv -c:v libx265', $report->sampleCommands['720p']);
        self::assertStringContainsString(' -b:v 2800000 -maxrate 4200000 -bufsize 5600000', $report->sampleCommands['720p']);
        self::assertStringContainsString(' -b:v 5000000 -maxrate 7500000 -bufsize 10000000', $report->sampleCommands['1080p']);
        self::assertStringContainsString(' -b:v 20000000 -maxrate 30000000 -bufsize 40000000', $report->sampleCommands['4K']);
        self::assertStringContainsString(' -x265-params "pools=6:frame-threads=2:log-level=error:', $report->sampleCommands['720p'], 'the stream command bounds the pools');
        self::assertStringEndsWith(' -b:v 2800000 -maxrate 4200000 -bufsize 5600000 -an -f null -', $report->sampleCommands['720p']);
        self::assertSame(['none', 'libx265', 'libx264', '(none)', 'No'], $report->acceleratorReference[0]);
        self::assertCount(6, $report->acceleratorReference);
    }

    public function testTheReportAndItsSampleCommandsTakeTheEncodersOwnRateFactor(): void
    {
        $report = $this->inspectPublishedProfile(EncoderProfile::software('libx264'), 1.25);

        self::assertSame(1.15, $report->streamRateFactor);
        self::assertStringContainsString(
            ' -b:v 5750000 -maxrate 8625000 -bufsize 11500000',
            $report->sampleCommands['1080p'],
        );
    }

    public function testLibsvtav1SampleCommandsTakeTheAverageRateAlone(): void
    {
        $report = $this->inspectPublishedProfile(EncoderProfile::software('libsvtav1'), 1.0);

        self::assertStringEndsWith(' -b:v 5250000 -an -f null -', $report->sampleCommands['1080p']);
        foreach ($report->sampleCommands as $command) {
            self::assertStringNotContainsString('-maxrate', $command);
            self::assertStringNotContainsString('-bufsize', $command);
        }
    }

    public function testHardwareReportResolvesDecodersForEachSourceAndForSampleCommands(): void
    {
        $report = $this->inspectPublishedProfile(EncoderProfile::fromEncoderName('hevc_nvenc'), 1.0);

        self::assertTrue($report->isHardware);
        self::assertSame('nvenc', $report->accelerator);
        self::assertSame('hevc_nvenc', $report->encoder);
        self::assertSame('', $report->decoder);
        self::assertSame('', $report->decoderFlags);
        self::assertSame('-hwaccel cuda -hwaccel_output_format cuda', $report->hwaccelFlags);
        self::assertSame('not measured (4096x2304 applies)', $report->maxEncodeFrame, 'a worker that reported no measurement');
        self::assertSame('4K', $report->largestTier);
        self::assertSame([
            'h264' => 'h264_cuvid',
            'hevc' => 'hevc_cuvid',
            'vvc' => '',
            'av1' => 'av1_cuvid',
            'mpeg2video' => 'mpeg2_cuvid',
            'vp9' => 'vp9_cuvid',
        ], $report->sourceDecoders);
        self::assertStringStartsWith('/usr/bin/ffmpeg -y -hwaccel cuda -hwaccel_output_format cuda -c:v h264_cuvid -format_whitelist mov,matroska,avi,asf -protocol_whitelist file -i source.mkv -c:v hevc_nvenc', $report->sampleCommands['720p']);
        self::assertSame([['bac', 'libbac', 'Yes', 'Yes'], ['fdk_aac', 'libfdk_aac', 'No', 'No'], ['ffmpeg', 'aac', 'Yes', 'Yes']], $report->aacImplementations);
    }

    public function testAHardwareSampleIsATestEncodeWithTheStreamCommandsFlagsAndScaledRates(): void
    {
        $report = $this->inspectPublishedProfile(EncoderProfile::fromEncoderName('hevc_nvenc'), 1.5);

        $encoderFlags = ' -c:v hevc_nvenc -tag:v hvc1 -pix_fmt yuv420p -profile:v main -preset p4 -spatial-aq 1 -g 180 -keyint_min 180 -force_key_frames "expr:gte(t,n_forced*6)"';
        self::assertStringEndsWith($encoderFlags . ' -b:v 4200000 -maxrate 6300000 -bufsize 8400000 -an -f null -', $report->sampleCommands['720p']);
        self::assertStringEndsWith($encoderFlags . ' -b:v 7500000 -maxrate 11250000 -bufsize 15000000 -an -f null -', $report->sampleCommands['1080p']);
        self::assertStringEndsWith($encoderFlags . ' -b:v 30000000 -maxrate 45000000 -bufsize 60000000 -an -f null -', $report->sampleCommands['4K']);
        foreach ($report->sampleCommands as $command) {
            self::assertStringNotContainsString('-movflags', $command);
            self::assertStringNotContainsString('/tmp/init_', $command);
        }
    }

    #[DataProvider('encoderFrames')]
    public function testReportsTheEncodersLargestFrameAndTheTallestTierItTakes(EncoderProfile $profile, string $maxEncodeFrame, string $largestTier): void
    {
        $report = $this->inspectPublishedProfile($profile, 1.0);

        self::assertSame($maxEncodeFrame, $report->maxEncodeFrame);
        self::assertSame($largestTier, $report->largestTier);
    }

    /** @return iterable<string, array{EncoderProfile, string, string}> */
    public static function encoderFrames(): iterable
    {
        yield 'VAAPI measured at DCI 8K' => [EncoderProfile::fromEncoderName('hevc_vaapi', '/dev/dri/renderD128')->withMaxFrame(8192, 4320), '8192x4320 (measured at worker start)', '8K'];
        yield 'VAAPI H.264 measured upright too' => [EncoderProfile::fromEncoderName('h264_vaapi', '/dev/dri/renderD128')->withMaxFrame(4096, 2304)->withMaxUprightFrame(2160, 3840), '4096x2304, or 2160x3840 upright (measured at worker start)', '4K'];
        yield 'NVENC measured at the common frame' => [EncoderProfile::fromEncoderName('hevc_nvenc')->withMaxFrame(4096, 2304), '4096x2304 (measured at worker start)', '4K'];
        yield 'libx264 at H.264 level 6.2' => [EncoderProfile::software('libx264'), 'not measured (software encoder)', '8K'];
        yield 'libsvtav1 at the common frame' => [EncoderProfile::software('libsvtav1'), 'not measured (software encoder)', '4K'];
        yield 'libvvenc at VVC level 6.3' => [EncoderProfile::software('libvvenc'), 'not measured (software encoder)', '10K'];
    }

    public function testMissingWorkerEvidenceIsUnavailable(): void
    {
        $store = new WorkerEncoderCapabilitiesSnapshotStore(sys_get_temp_dir() . '/absent-baander-' . (random_bytes(8) |> bin2hex(...)));
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Worker encoder capabilities are unavailable');
        new HardwareTranscodeDiagnostics($store, new StubAacImplementationProbe(['libbac', 'aac'], ['libbac', 'aac']), '/usr/bin/ffmpeg')->inspect();
    }

    private function inspectPublishedProfile(EncoderProfile $profile, float $multiplier): HardwareTranscodeDiagnosticsReport
    {
        $directory = sys_get_temp_dir() . '/baander-diagnostics-' . (random_bytes(8) |> bin2hex(...));
        $path = $directory . '/capabilities.json';
        $store = new WorkerEncoderCapabilitiesSnapshotStore($path);
        try {
            $store->publish($profile, $multiplier, 'worker-baander');
            return new HardwareTranscodeDiagnostics($store, new StubAacImplementationProbe(['libbac', 'aac'], ['libbac', 'aac']), '/usr/bin/ffmpeg')->inspect();
        } finally {
            unlink($path);
            rmdir($directory);
        }
    }
}
