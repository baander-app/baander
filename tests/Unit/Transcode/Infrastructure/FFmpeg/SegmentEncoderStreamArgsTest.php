<?php

declare(strict_types=1);

namespace Tests\Unit\Transcode\Infrastructure\FFmpeg;

use App\Shared\Application\DTO\DeploymentProfile;
use App\Transcode\Application\Service\MediaExecutionPolicy;
use App\Transcode\Domain\ValueObject\AacImplementation;
use App\Transcode\Domain\ValueObject\AudioProfile;
use App\Transcode\Domain\ValueObject\EncoderProfile;
use App\Transcode\Domain\ValueObject\HardwareAccelerator;
use App\Transcode\Domain\ValueObject\QualityTier;
use App\Transcode\Domain\ValueObject\SubtitleBurnIn;
use App\Transcode\Domain\ValueObject\VideoProbeResult;
use App\Transcode\Infrastructure\FFmpeg\SegmentEncoder;
use App\Transcode\Infrastructure\FFmpeg\VideoSourceInput;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * Tests for SegmentEncoder::buildStreamArgs() — the FFmpeg argv builder for
 * the long-lived streaming process.
 *
 * buildStreamArgs returns a list<string> (argv array), NOT a shell string.
 * proc_open consumes the array directly, bypassing the shell entirely, so
 * argument values cannot be interpreted as shell metacharacters.
 */
final class SegmentEncoderStreamArgsTest extends TestCase
{
    private function encoder(
        HardwareAccelerator $accel = HardwareAccelerator::None,
        string $codec = 'libx265',
        float $bitrateMultiplier = 1.0,
    ): SegmentEncoder {
        $profile = new EncoderProfile($accel, $codec, '', '', '', '');

        return new SegmentEncoder(new MediaExecutionPolicy(new DeploymentProfile()), $profile, $bitrateMultiplier);
    }

    /**
     * @param list<string> $args
     * @return list<string> the values of -b:v, -maxrate and -bufsize
     */
    private static function rateControl(array $args): array
    {
        return array_map(static fn(string $flag): string => $args[array_search($flag, $args, true) + 1], ['-b:v', '-maxrate', '-bufsize']);
    }

    /**
     * @param list<string> $args
     * @return list<string>
     */
    private static function inputArguments(array $args, int $ordinal): array
    {
        $inputs = array_keys($args, '-i', true);
        self::assertArrayHasKey($ordinal, $inputs);
        $start = $ordinal === 0 ? 0 : $inputs[$ordinal - 1] + 2;

        return array_slice($args, $start, $inputs[$ordinal] + 2 - $start);
    }

    #[DataProvider('independentAudioInputs')]
    public function testAudioPrerollPreservesItsClockWithoutChangingVideoSeek(
        ?float $origin,
        float $rate,
        int $start,
        bool $videoSeeks,
        ?float $audioSeek,
        ?float $audioOffset,
    ): void
    {
        $args = $this->encoder()->buildStreamArgs(VideoSourceInput::file('/source.mkv'), QualityTier::p720(), '', '/output',
            startSegment: $start, audioStreamIndex: 2, sourceFrameRate: $rate, sourceTimestampOrigin: $origin);
        self::assertCount(2, array_keys($args, '-i', true));
        $video = self::inputArguments($args, 0);
        $audio = self::inputArguments($args, 1);
        self::assertSame('/source.mkv', array_last($video));
        self::assertSame('/source.mkv', array_last($audio));
        $clause = ['-format_whitelist', 'mov,matroska,avi,asf', '-protocol_whitelist', 'file', '-i', '/source.mkv'];
        self::assertSame($clause, array_slice($video, -6), 'The video input opens only a library video container');
        self::assertSame($clause, array_slice($audio, -6), 'The audio input opens only a library video container');
        self::assertSame('2', $audio[array_search('-threads', $audio, true) + 1]);
        foreach (['-vn', '-sn', '-dn'] as $flag) {
            self::assertContains($flag, $audio);
        }
        foreach (['-hwaccel', '-hwaccel_device', '-hwaccel_output_format', '-re', '-readrate'] as $flag) {
            self::assertNotContains($flag, $audio);
        }
        self::assertContains('0:V:0', $args);
        self::assertContains('1:a:2', $args);
        self::assertSame($videoSeeks, in_array('-ss', $video, true));
        self::assertSame($audioSeek !== null && $rate > 0 && $rate < 1, in_array('-noaccurate_seek', $audio, true));
        if ($videoSeeks) {
            self::assertSame(sprintf('%.6f', ($origin ?? 0) + $start * 6), $video[array_search('-ss', $video, true) + 1]);
        }
        if ($audioSeek !== null) {
            self::assertSame(sprintf('%.6f', $audioSeek), $audio[array_search('-ss', $audio, true) + 1]);
        } else {
            self::assertNotContains('-ss', $audio);
        }
        if ($audioOffset !== null) {
            self::assertSame(sprintf('%.6f', $audioOffset), $audio[array_search('-itsoffset', $audio, true) + 1]);
        } else {
            self::assertNotContains('-itsoffset', $audio);
        }
        self::assertSame($origin === null ? 0 : 1, array_keys($args, '-copyts', true) |> count(...));
        foreach ([$video, $audio] as $input) {
            if ($origin !== null) {
                self::assertSame('1', $input[array_search('-seek_timestamp', $input, true) + 1]);
                self::assertSame(sprintf('%.6f', -($origin + $start * 6)), $input[array_search('-itsoffset', $input, true) + 1]);
            } else {
                self::assertNotContains('-seek_timestamp', $input);
            }
        }
        if ($origin === null) {
            self::assertNotContains('-itsoffset', $video);
        }
        self::assertStringNotContainsString('asetpts', implode(',', $args));
        if ($rate > 0 && $rate < 1 && $start > 0) {
            self::assertSame('atrim=start=0,aresample=first_pts=0,apad=packet_size=1024', $args[array_search('-af', $args, true) + 1]);
        }
    }

    /** @return iterable<string, array{?float, float, int, bool, ?float, ?float}> */
    public static function independentAudioInputs(): iterable
    {
        yield 'ordinary fresh' => [null, 25.0, 0, false, null, null];
        yield 'ordinary seek' => [null, 25.0, 2, true, 12.0, null];
        yield 'ordinary anchored seek' => [4.0, 25.0, 2, true, 16.0, -16.0];
        yield 'sparse fresh anchored' => [4.0, 0.1, 0, false, null, -4.0];
        yield 'sparse fresh unanchored' => [null, 0.1, 0, false, null, null];
        yield 'sparse early anchored seek retains video preroll' => [4.0, 0.1, 1, false, null, -10.0];
        yield 'sparse second interval anchored seek' => [4.0, 0.1, 2, true, 6.0, -16.0];
        yield 'sparse later anchored seek' => [4.0, 0.1, 4, true, 18.0, -28.0];
        yield 'sparse early unanchored seek reads audio from beginning' => [null, 0.1, 1, true, null, -6.0];
        yield 'sparse second interval unanchored seek' => [null, 0.1, 2, true, 2.0, -10.0];
        yield 'sparse later unanchored seek' => [null, 0.1, 4, true, 14.0, -10.0];
        yield 'explicit zero anchored early seek' => [0.0, 0.1, 1, false, null, -6.0];
        yield 'explicit zero anchored late seek' => [0.0, 0.1, 4, true, 14.0, -24.0];
        yield 'exact first interval anchored omits audio seek' => [4.0, 1 / 6, 1, true, null, -10.0];
        yield 'exact first interval unanchored omits audio seek' => [null, 1 / 6, 1, true, null, -6.0];
        yield 'shorter sparse interval' => [null, 0.5, 1, true, 4.0, -2.0];
        yield 'one fps does not add preroll' => [null, 1.0, 1, true, 6.0, null];
        yield 'unknown fps does not add preroll' => [null, 0.0, 1, true, 6.0, null];
    }

    public function testLibvvencSetsClosedGopsAndItsFrameRateKeyframePeriod(): void
    {
        $args = $this->encoder(codec: 'libvvenc')->buildStreamArgs(
            VideoSourceInput::file('/video/source.mkv'),
            QualityTier::p720(),
            '',
            '/output',
            sourceFrameRate: 24.0,
        );

        self::assertSame('libvvenc', $args[array_search('-c:v', $args, true) + 1]);
        self::assertSame('vvc1', $args[array_search('-tag:v', $args, true) + 1]);
        self::assertSame('yuv420p10le', $args[array_search('-pix_fmt', $args, true) + 1]);
        self::assertStringContainsString('POC0IDR=1', $args[array_search('-vvenc-params', $args, true) + 1]);
        self::assertStringContainsString('IntraPeriod=144', $args[array_search('-vvenc-params', $args, true) + 1]);
        self::assertSame('6', $args[array_search('-threads:v', $args, true) + 1]);

        $sparse = $this->encoder(codec: 'libvvenc')->buildStreamArgs(
            VideoSourceInput::file('/video/source.mkv'),
            QualityTier::p720(),
            '',
            '/output',
            sourceFrameRate: 0.1,
        );
        self::assertStringContainsString('IntraPeriod=6', $sparse[array_search('-vvenc-params', $sparse, true) + 1]);
    }

    public function testSoftwareEncoderBoundsItsInternalWorkerPool(): void
    {
        foreach (['libx264', 'libx265', 'libvvenc'] as $codec) {
            $args = $this->encoder(codec: $codec)->buildStreamArgs(VideoSourceInput::file('/video/source.mkv'), QualityTier::p720(), '', '/output');
            self::assertSame('6', $args[array_search('-threads:v', $args, true) + 1], $codec);
        }
        $args = $this->encoder()->buildStreamArgs(VideoSourceInput::file('/video/source.mkv'), QualityTier::p720(), '', '/output');
        $parameters = $args[array_search('-x265-params', $args, true) + 1];
        self::assertStringContainsString('pools=6', $parameters);
        self::assertStringContainsString('frame-threads=2', $parameters);
    }

    public function testDashMp4UsesSignedCompositionOffsetsWithoutDisablingEditLists(): void
    {
        $args = $this->encoder()->buildStreamArgs(VideoSourceInput::file('/videos/source.mkv'), QualityTier::p720(), '', '/output');
        $option = array_search('-format_options', $args, true);
        self::assertNotFalse($option);
        self::assertSame('movflags=+negative_cts_offsets', $args[$option + 1]);
        self::assertNotContains('-use_editlist', $args);
        self::assertNotContains('-bf', $args);
    }

    public function testBuildStreamArgsProducesSeparateNativeDashTracksAndHlsIndexes(): void
    {
        $args = $this->encoder()->buildStreamArgs(
            VideoSourceInput::file('/videos/source.mkv'),
            QualityTier::p720(),
            '',
            '/out/p720',
        );

        self::assertSame('/usr/bin/ffmpeg', $args[0]);
        self::assertContains('-hide_banner', $args);
        self::assertContains('-nostats', $args);
        self::assertContains('error', $args);
        self::assertContains('-f', $args);
        self::assertContains('dash', $args);
        self::assertSame('mp4', $args[array_search('-dash_segment_type', $args, true) + 1]);
        self::assertSame('6', $args[array_search('-seg_duration', $args, true) + 1]);
        self::assertSame('1', $args[array_search('-hls_playlist', $args, true) + 1]);
        self::assertSame(
            'id=0,seg_duration=5.933,streams=v id=1,streams=a',
            $args[array_search('-adaptation_sets', $args, true) + 1],
        );
        self::assertSame('init-$RepresentationID$.mp4', $args[array_search('-init_seg_name', $args, true) + 1]);
        self::assertSame('track-$RepresentationID$-seg-$Number%05d$.m4s', $args[array_search('-media_seg_name', $args, true) + 1]);
        self::assertSame('/out/p720/manifest.mpd', array_last($args));
        self::assertContains('0:V:0', $args);
        self::assertContains('1:a:0', $args);
        self::assertContains('aac', $args);
    }

    #[DataProvider('audioProfiles')]
    public function testAudioProfileUsesItsEncoderAndSettingsWithMp4Dash(AudioProfile $profile, string $encoder): void
    {
        $args = $this->encoder()->buildStreamArgs(VideoSourceInput::file('/source.mkv'), QualityTier::p720(), '', '/output',
            audioProfile: $profile, audioFilters: 'volume=0.5', sourceFrameRate: 25.0);

        self::assertSame(1, array_keys($args, '-shortest', true) |> count(...));
        self::assertLessThan(array_search('-f', $args, true), array_search('-shortest', $args, true));
        foreach ([
            '-c:a' => $encoder,
            '-b:a' => (string) $profile->bitrate,
            '-ac' => (string) $profile->channelCount,
            '-ar' => (string) $profile->sampleRate,
            '-threads:a' => '1',
            '-af' => 'volume=0.5,aresample=first_pts=0,apad=packet_size=1024',
            '-dash_segment_type' => 'mp4',
            '-format_options' => 'movflags=+negative_cts_offsets',
            '-adaptation_sets' => 'id=0,seg_duration=5.920,streams=v id=1,streams=a',
        ] as $option => $expected) {
            $index = array_search($option, $args, true);
            self::assertNotFalse($index, $option);
            self::assertSame($expected, $args[$index + 1], $option);
        }
    }

    /** @return iterable<string, array{AudioProfile, string}> */
    public static function audioProfiles(): iterable
    {
        yield 'Opus stereo' => [AudioProfile::opusStereo(), 'libopus'];
        yield 'AAC stereo' => [AudioProfile::streamingStereo(), 'aac'];
        yield 'AAC mobile mono' => [AudioProfile::mobileMono(), 'aac'];
        yield 'AAC surround' => [AudioProfile::streaming51(), 'aac'];
    }

    public function testVideoOrdinalCountsOnlyNonAttachedVideoStreams(): void
    {
        $args = $this->encoder()->buildStreamArgs(VideoSourceInput::file('/source.mp4'), QualityTier::p720(), '', '/output',
            videoStreamIndex: 1, audioStreamIndex: 2);
        $maps = [];
        foreach ($args as $index => $argument) {
            if ($argument === '-map') {
                $maps[] = $args[$index + 1];
            }
        }
        self::assertSame(['0:V:1', '1:a:2'], $maps);
    }

    public function testBuildStreamArgsIncludesBitrateFlagsFromTier(): void
    {
        $tier = QualityTier::p720();
        $args = $this->encoder()->buildStreamArgs(VideoSourceInput::file('/src.mkv'), $tier, '', '/out');

        self::assertContains('-b:v', $args);
        self::assertContains((string) $tier->videoBitrate, $args);
        self::assertContains('-maxrate', $args);
        self::assertContains((string) $tier->maxBitrate, $args);
        self::assertContains('-bufsize', $args);
        self::assertContains((string) $tier->bufferSize, $args);
    }

    public function testAnSvtAv1EncodeTargetsItsAverageRateWithoutAPeakRate(): void
    {
        $args = $this->encoder(codec: 'libsvtav1')->buildStreamArgs(VideoSourceInput::file('/src.mkv'), QualityTier::p720(), '', '/out');

        self::assertSame('2940000', $args[array_search('-b:v', $args, true) + 1]);
        self::assertNotContains('-maxrate', $args, 'SVT-AV1 refuses a peak rate outside capped CRF mode');
        self::assertNotContains('-bufsize', $args);
        self::assertNotContains('-crf', $args);
        self::assertSame(1, array_keys($args, '-svtav1-params', true) |> count(...));
        self::assertSame('lp=2:fast-decode=1:tune=0:keyint=180:maxsection-pct=150', $args[array_search('-svtav1-params', $args, true) + 1]);
    }

    #[DataProvider('encodersOf8K')]
    public function testAn8KTierEncodeScalesToItsFrameAtItsRates(HardwareAccelerator $accelerator, string $codec): void
    {
        $probe = VideoProbeResult::fromProbeOutput(['streams' => [['codec_type' => 'video', 'width' => 12288, 'height' => 6912]]]);
        $tier = QualityTier::fromString('8K');
        $encoder = $this->encoder($accelerator, $codec);

        $filters = $encoder->buildVideoFilters($probe, $tier);
        $args = $encoder->buildStreamArgs(VideoSourceInput::file('/source.mkv'), $tier, $filters, '/output');

        self::assertStringContainsString('7680:4320', $args[array_search('-vf', $args, true) + 1]);
        self::assertSame(['56000000', '84000000', '112000000'], self::rateControl($args));
        self::assertSame([$codec, 'hvc1'], [$args[array_search('-c:v', $args, true) + 1], $args[array_search('-tag:v', $args, true) + 1]]);
        // The encoder signals the level its frame, rate and bitrates need; the tier declares level 6.2.
        self::assertNotContains('-level', $args);
        self::assertSame('hvc1.1.6.L186.B0', $tier->rfc6381Codec);
    }

    /** @return iterable<string, array{HardwareAccelerator, string}> */
    public static function encodersOf8K(): iterable
    {
        yield 'libx265' => [HardwareAccelerator::None, 'libx265'];
        yield 'NVENC HEVC' => [HardwareAccelerator::Nvenc, 'hevc_nvenc'];
    }

    #[DataProvider('hardwareEncoders')]
    public function testAHardwareEncodeScalesItsRatesAndBufferByTheBitrateMultiplier(HardwareAccelerator $accelerator, string $codec): void
    {
        $args = $this->encoder($accelerator, $codec, 1.5)->buildStreamArgs(VideoSourceInput::file('/src.mkv'), QualityTier::p1080(), '', '/out');

        self::assertSame(['7500000', '11250000', '15000000'], self::rateControl($args));
    }

    /** @return iterable<string, array{HardwareAccelerator, string}> */
    public static function hardwareEncoders(): iterable
    {
        yield 'NVENC HEVC' => [HardwareAccelerator::Nvenc, 'hevc_nvenc'];
        yield 'Quick Sync HEVC' => [HardwareAccelerator::Qsv, 'hevc_qsv'];
    }

    #[DataProvider('softwareEncoders')]
    public function testASoftwareEncodeIgnoresTheBitrateMultiplier(string $codec, string $rate): void
    {
        $build = fn(float $multiplier): array => $this->encoder(codec: $codec, bitrateMultiplier: $multiplier)
            ->buildStreamArgs(VideoSourceInput::file('/src.mkv'), QualityTier::p1080(), '', '/out');
        $args = $build(1.5);

        self::assertSame($build(1.0), $args);
        self::assertSame($rate, $args[array_search('-b:v', $args, true) + 1]);
    }

    /** @return iterable<string, array{string, string}> */
    public static function softwareEncoders(): iterable
    {
        yield 'libx265' => ['libx265', '5000000'];
        yield 'libx264' => ['libx264', '5750000'];
    }

    public function testAHardwareWorkersTextBurnInEncodesWithLibx264AtItsRates(): void
    {
        $args = $this->encoder(HardwareAccelerator::Nvenc, 'hevc_nvenc', 1.5)->buildStreamArgs(
            VideoSourceInput::file('/src.mkv'),
            QualityTier::p1080(),
            '',
            '/out',
            subtitleBurnIn: new SubtitleBurnIn('/subtitles/en.ass'),
        );

        $encoders = array_map(static fn(int $index): string => $args[$index + 1], array_keys($args, '-c:v', true));
        self::assertSame(['libx264'], $encoders);
        self::assertSame(['5750000', '8625000', '11500000'], self::rateControl($args));
    }

    #[DataProvider('invalidBitrateMultipliers')]
    public function testABitrateMultiplierThatIsNotAFiniteNumberAboveZeroIsRefused(float $multiplier): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('HW_BITRATE_MULTIPLIER');

        $this->encoder(HardwareAccelerator::Nvenc, 'hevc_nvenc', $multiplier);
    }

    /** @return iterable<string, array{float}> */
    public static function invalidBitrateMultipliers(): iterable
    {
        yield 'zero' => [0.0];
        yield 'negative' => [-1.0];
        yield 'not a number' => [NAN];
        yield 'infinite' => [INF];
    }

    public function testBuildStreamArgsIncludesVideoFiltersWhenProvided(): void
    {
        $args = $this->encoder()->buildStreamArgs(
            VideoSourceInput::file('/src.mkv'),
            QualityTier::p720(),
            'scale=-2:720',
            '/out',
        );

        $vfIndex = array_search('-vf', $args, true);
        self::assertNotFalse($vfIndex);
        self::assertSame('scale=-2:720', $args[$vfIndex + 1]);
    }

    public function testBuildStreamArgsOmitsSeekFlagsWhenStartSegmentNull(): void
    {
        $args = $this->encoder()->buildStreamArgs(VideoSourceInput::file('/src.mkv'), QualityTier::p720(), '', '/out');

        self::assertNotContains('-ss', $args);
        self::assertNotContains('-start_number', $args);
        self::assertNotContains('-hls_start_number', $args);
    }

    public function testBuildStreamArgsSeeksInputWhileNativeNumberingRemainsGenerationLocal(): void
    {
        $startSegment = 30;
        $expectedStart = sprintf('%.6f', $startSegment * SegmentEncoder::getSegmentDuration());

        $args = $this->encoder()->buildStreamArgs(VideoSourceInput::file('/src.mkv'), QualityTier::p720(), '', '/out', $startSegment);

        $ssIndex = array_search('-ss', $args, true);
        self::assertNotFalse($ssIndex);
        self::assertSame($expectedStart, $args[$ssIndex + 1]);

        self::assertNotContains('-start_number', $args);
    }

    public function testBuildStreamArgsReturnsArrayNotString(): void
    {
        $args = $this->encoder()->buildStreamArgs(VideoSourceInput::file('/source dir/track;literal.mkv'), QualityTier::p720(), '', '/out');
        // Exercise argv delivery rather than reasserting the declared PHP type.
        $process = new Process([PHP_BINARY, '-r',
            'echo json_encode(array_slice($argv, 1), JSON_THROW_ON_ERROR);', '--', ...$args]);
        $process->setTimeout(5);
        $process->mustRun();
        self::assertSame($args, json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR));
    }

    /**
     * Command-injection guard for the streaming FFmpeg path.
     *
     * Because buildStreamArgs returns an argv array consumed by proc_open's
     * array form (no sh -c), shell metacharacters in argument values are
     * passed literally to execve and cannot invoke a separate command. This
     * test proves a malicious source path containing shell syntax is treated
     * as a single literal argument, not executed.
     */
    public function testBuildStreamArgsTreatsShellMetacharactersInPathAsLiteral(): void
    {
        $malicious = '/videos/$(rm -rf /).mkv';

        $args = $this->encoder()->buildStreamArgs(VideoSourceInput::file($malicious), QualityTier::p720(), '', '/out');

        // The malicious path appears as a single, intact argument value.
        $iIndex = array_search('-i', $args, true);
        self::assertNotFalse($iIndex);
        self::assertSame($malicious, $args[$iIndex + 1]);

        // And it does NOT appear split across multiple args or as a separate token.
        $injectionTokens = array_filter(
            $args,
            static fn (string $a) => $a === '$(rm' || $a === '-rf' || $a === '/).mkv',
        );
        self::assertSame([], $injectionTokens, 'Shell metacharacters must not be split into separate argv tokens');
    }

    public function testBuildStreamArgsCarriesEncoderFlagsForH265(): void
    {
        $args = $this->encoder()->buildStreamArgs(VideoSourceInput::file('/src.mkv'), QualityTier::p720(), '', '/out');

        // libx265 flags from VideoProcessingRules::codecFlags('libx265')
        self::assertContains('-c:v', $args);
        self::assertContains('libx265', $args);
        self::assertContains('-tag:v', $args);
        self::assertContains('hvc1', $args);
    }
    public function testHardwareDeviceIsDeliveredAsOneLiteralArgument(): void
    {
        $profile = new EncoderProfile(HardwareAccelerator::Vaapi, 'hevc_vaapi', 'h264', 'vaapi',
            '/dev/dri/device with spaces', 'vaapi');
        $encoder = new SegmentEncoder(new MediaExecutionPolicy(new DeploymentProfile()), $profile);
        $args = $encoder->buildStreamArgs(VideoSourceInput::file('/source.mp4'), QualityTier::p720(), '', '/output');
        self::assertSame('/dev/dri/device with spaces', $args[array_search('-hwaccel_device', $args, true) + 1]);
        $video = self::inputArguments($args, 0);
        $audio = self::inputArguments($args, 1);
        self::assertSame('/dev/dri/device with spaces', $video[array_search('-hwaccel_device', $video, true) + 1]);
        self::assertSame('h264', $video[array_search('-c:v', $video, true) + 1]);
        foreach (['-hwaccel', '-hwaccel_device', '-hwaccel_output_format', '-c:v'] as $flag) {
            self::assertNotContains($flag, $audio);
        }
    }

    public function testSparseAudioPrerollDoesNotChangeVideoOnlyOrHardwareInputOptions(): void
    {
        $profile = new EncoderProfile(HardwareAccelerator::Vaapi, 'hevc_vaapi', 'h264', 'vaapi',
            '/dev/dri/device with spaces', 'vaapi');
        $encoder = new SegmentEncoder(new MediaExecutionPolicy(new DeploymentProfile()), $profile);
        foreach ([null, 4.0] as $origin) {
            $args = $encoder->buildStreamArgs(VideoSourceInput::file('/source.mkv'), QualityTier::p720(), '', '/output',
                startSegment: 4, audioStreamIndex: 2, sourceFrameRate: 0.1, sourceTimestampOrigin: $origin);
            $videoOnly = $encoder->buildStreamArgs(VideoSourceInput::file('/source.mkv'), QualityTier::p720(), '', '/output',
                startSegment: 4, hasAudio: false, sourceFrameRate: 0.1, sourceTimestampOrigin: $origin);
            self::assertSame(self::inputArguments($videoOnly, 0), self::inputArguments($args, 0));
            self::assertCount(1, array_keys($videoOnly, '-i', true));
            self::assertNotContains('-af', $videoOnly);
            $offset = $origin === null ? ['-itsoffset', '-10.000000'] : ['-seek_timestamp', '1', '-itsoffset', '-28.000000'];
            self::assertSame(['-threads', '2', '-vn', '-sn', '-dn', ...$offset,
                '-ss', $origin === null ? '14.000000' : '18.000000', '-noaccurate_seek',
                '-format_whitelist', 'mov,matroska,avi,asf', '-protocol_whitelist', 'file', '-i', '/source.mkv'],
                self::inputArguments($args, 1));
            self::assertContains('1:a:2', $args);
            self::assertSame('2', $args[array_search('-threads:v', $args, true) + 1]);
        }
    }

    public function testVideoOnlyOutputOmitsAudioMappingAndFilters(): void
    {
        $args = $this->encoder()->buildStreamArgs(VideoSourceInput::file('/source.mp4'), QualityTier::p720(), '', '/output',
            audioFilters: 'aformat=channel_layouts=stereo', hasAudio: false);
        self::assertNotContains('1:a:0', $args);
        self::assertNotContains('-c:a', $args);
        self::assertNotContains('-b:a', $args);
        self::assertNotContains('-af', $args);
        self::assertSame('mp4', $args[array_search('-dash_segment_type', $args, true) + 1]);
        self::assertSame('id=0,seg_duration=5.933,streams=v', $args[array_search('-adaptation_sets', $args, true) + 1]);
        self::assertNotContains('-shortest', $args);
        self::assertNotContains('-max_interleave_delta', $args);
        self::assertCount(1, array_keys($args, '-i', true));
    }

    #[DataProvider('audioProfiles')]
    public function testSparseSeekRetainsAudioEncoderSettings(AudioProfile $profile, string $encoder): void
    {
        $args = $this->encoder()->buildStreamArgs(VideoSourceInput::file('/source.mkv'), QualityTier::p720(), '', '/output',
            startSegment: 1, audioProfile: $profile, audioFilters: 'volume=0.5', sourceFrameRate: 0.1);
        self::assertSame(1, array_keys($args, '-shortest', true) |> count(...));
        self::assertLessThan(array_search('-f', $args, true), array_search('-shortest', $args, true));
        foreach ([
            '-c:a' => $encoder,
            '-b:a' => (string) $profile->bitrate,
            '-ac' => (string) $profile->channelCount,
            '-ar' => (string) $profile->sampleRate,
            '-threads:a' => '1',
            '-af' => 'atrim=start=0,volume=0.5,aresample=first_pts=0,apad=packet_size=1024',
        ] as $option => $expected) {
            $index = array_search($option, $args, true);
            self::assertNotFalse($index, $option);
            self::assertSame($expected, $args[$index + 1], $option);
        }
    }

    /** @param string $shortest six seconds less two frames, at most 30 of them a second */
    #[DataProvider('ordinaryFrameRates')]
    public function testAnOrdinaryFrameRateChangesOnlyTheShortestVideoSegment(float $rate, string $shortest): void
    {
        $arguments = fn(float $sourceFrameRate): array => $this->encoder()->buildStreamArgs(
            VideoSourceInput::file('/source.mkv'),
            QualityTier::p720(),
            'scale=-2:720,fps=30',
            '/output',
            startSegment: 1,
            audioFilters: 'aformat=channel_layouts=stereo',
            sourceFrameRate: $sourceFrameRate,
        );
        $expected = $arguments(0.0);
        $adaptationSets = array_search('-adaptation_sets', $expected, true) + 1;
        $expected[$adaptationSets] = 'id=0,seg_duration=' . $shortest . ',streams=v id=1,streams=a';

        self::assertSame($expected, $arguments($rate));
    }

    /** @return iterable<string, array{float, string}> */
    public static function ordinaryFrameRates(): iterable
    {
        yield 'unknown' => [0.0, '5.933'];
        yield 'negative' => [-0.1, '5.933'];
        yield 'one fps boundary' => [1.0, '4.000'];
        yield 'fractional ordinary' => [24000 / 1001, '5.917'];
        yield 'at the upper cap' => [30.0, '5.933'];
        yield 'above upper cap' => [60.0, '5.933'];
        yield 'positive infinity' => [INF, '5.933'];
        yield 'negative infinity' => [-INF, '5.933'];
        yield 'not a number' => [NAN, '5.933'];
    }

    #[DataProvider('sparseArguments')]
    public function testSparseFramesPreserveFilterOrderAndSeekPreroll(
        string $codec,
        float $rate,
        ?int $start,
        string $videoFilters,
        string $audioFilters,
        bool $hasAudio,
    ): void {
        $args = $this->encoder(codec: $codec)->buildStreamArgs(VideoSourceInput::file('/source.mkv'), QualityTier::p720(), $videoFilters, '/output',
            startSegment: $start, audioFilters: $audioFilters, hasAudio: $hasAudio, sourceFrameRate: $rate);
        self::assertSame(($videoFilters === '' ? '' : $videoFilters . ',') . 'fps=1:start_time=0:round=up',
            $args[array_search('-vf', $args, true) + 1]);
        $bframes = array_search('-bf:v', $args, true);
        self::assertNotFalse($bframes);
        self::assertSame('0', $args[$bframes + 1]);
        self::assertGreaterThan(array_search('-c:v', $args, true), $bframes);
        $seeking = $start !== null && $start > 0;
        if ($seeking) {
            $seek = array_search('-ss', $args, true);
            self::assertNotFalse($seek);
            self::assertSame(sprintf('%.6f', $start * 6.0), $args[$seek + 1]);
            self::assertSame('-noaccurate_seek', $args[$seek + 2]);
            self::assertLessThan(array_search('-i', $args, true), $seek);
        } else {
            self::assertNotContains('-ss', $args);
            self::assertNotContains('-noaccurate_seek', $args);
        }
        $expectedAudio = $seeking ? 'atrim=start=0' . ($audioFilters === '' ? '' : ',' . $audioFilters) : $audioFilters;
        $expectedAudio = ($expectedAudio === '' ? '' : $expectedAudio . ',') . 'aresample=first_pts=0,apad=packet_size=1024';
        if ($hasAudio) {
            self::assertSame($expectedAudio, $args[array_search('-af', $args, true) + 1]);
            self::assertStringNotContainsString('asetpts', $expectedAudio);
        } else {
            self::assertNotContains('-af', $args);
        }
        self::assertSame('mp4', $args[array_search('-dash_segment_type', $args, true) + 1]);
        self::assertSame('movflags=+negative_cts_offsets', $args[array_search('-format_options', $args, true) + 1]);
        self::assertSame(in_array($codec, ['libx264', 'libx265'], true) ? '6' : '2', $args[array_search('-threads:v', $args, true) + 1]);
        self::assertSame('1', $args[array_search('-threads', $args, true) + 1]);
    }

    /** @return iterable<string, array{string, float, ?int, string, string, bool}> */
    public static function sparseArguments(): iterable
    {
        yield 'fresh empty filters' => ['libx264', 0.1, null, '', '', true];
        yield 'zero seek preserves audio chain' => ['libx265', 0.999999, 0, 'scale=-2:720', 'aformat=channel_layouts=stereo', true];
        yield 'seek prefixes existing chain' => ['libx264', 0.1, 1, 'yadif,scale=-2:720', 'aformat=channel_layouts=stereo', true];
        yield 'seek creates trim filter' => ['libx265', 1 / 12, 3, '', '', true];
        yield 'seek video only' => ['libx264', 0.1, 1, 'scale=-2:720', 'unused', false];
    }

    #[DataProvider('sparseEncoderCodecs')]
    public function testSparseLookaheadSettingsStayWithinTheirSoftwareEncoder(string $codec): void
    {
        $args = $this->encoder(codec: $codec)->buildStreamArgs(VideoSourceInput::file('/source.mkv'), QualityTier::p720(), '', '/output',
            sourceFrameRate: 0.1);
        if ($codec === 'libx264') {
            $lookahead = array_search('-rc-lookahead:v', $args, true);
            self::assertNotFalse($lookahead);
            self::assertSame('0', $args[$lookahead + 1]);
            self::assertGreaterThan(array_search('-c:v', $args, true), $lookahead);
        } else {
            self::assertNotContains('-rc-lookahead:v', $args);
        }
        if ($codec === 'libx265') {
            self::assertSame(1, array_keys($args, '-x265-params', true) |> count(...));
            $parameters = $args[array_search('-x265-params', $args, true) + 1];
            self::assertSame('pools=6:frame-threads=2:log-level=error:rc-lookahead=0:no-sao=1:no-deblock=1:no-scenecut=1:keyint=180:min-keyint=180', $parameters);
        } else {
            self::assertNotContains('-x265-params', $args);
        }
        if ($codec === 'libsvtav1') {
            self::assertStringContainsString('lp=2:fast-decode=1', $args[array_search('-svtav1-params', $args, true) + 1]);
        }
    }

    /** @return iterable<string, array{string}> */
    public static function sparseEncoderCodecs(): iterable
    {
        foreach (['libx264', 'libx265', 'h264_nvenc', 'hevc_vaapi', 'libsvtav1'] as $codec) {
            yield $codec => [$codec];
        }
    }

    public function testExplicitOriginKeepsFreshAndSeekPresentationSourceRelative(): void
    {
        foreach ([0, 1, 4] as $start) {
            $args = $this->encoder()->buildStreamArgs(VideoSourceInput::file('/source.mkv'), QualityTier::p720(), '', '/output',
                startSegment: $start, sourceFrameRate: 0.1, sourceTimestampOrigin: 4.0);
            $input = array_search('-i', $args, true);
            self::assertLessThan($input, array_search('-copyts', $args, true));
            self::assertSame('1', $args[array_search('-seek_timestamp', $args, true) + 1]);
            self::assertSame(sprintf('%.6f', -(4 + $start * 6)), $args[array_search('-itsoffset', $args, true) + 1]);
            $videoInput = self::inputArguments($args, 0);
            if ($start < 2) {
                self::assertNotContains('-ss', $videoInput);
                self::assertNotContains('-noaccurate_seek', $args);
            } else {
                self::assertSame(sprintf('%.6f', 4 + $start * 6), $args[array_search('-ss', $args, true) + 1]);
                self::assertContains('-noaccurate_seek', $args);
            }
        }
    }

    #[DataProvider('originSeekBoundaries')]
    public function testVerifiedOriginSeeksOnlyAfterFirstFrameInterval(?float $origin, float $rate, int $start, bool $inputSeek): void
    {
        $args = $this->encoder()->buildStreamArgs(VideoSourceInput::file('/source.mkv'), QualityTier::p720(), '', '/output',
            startSegment: $start, sourceFrameRate: $rate, sourceTimestampOrigin: $origin);
        $videoInput = self::inputArguments($args, 0);
        if ($inputSeek) {
            self::assertSame(sprintf('%.6f', ($origin ?? 0.0) + $start * 6), $args[array_search('-ss', $args, true) + 1]);
            self::assertContains('-noaccurate_seek', $args);
        } else {
            self::assertNotContains('-ss', $videoInput);
            self::assertNotContains('-noaccurate_seek', $args);
        }
        if ($origin !== null) {
            self::assertContains('-copyts', $args);
            self::assertSame('1', $args[array_search('-seek_timestamp', $args, true) + 1]);
            self::assertSame(sprintf('%.6f', -($origin + $start * 6)), $args[array_search('-itsoffset', $args, true) + 1]);
        }
        if ($start > 0) {
            self::assertSame('atrim=start=0,aresample=first_pts=0,apad=packet_size=1024', $args[array_search('-af', $args, true) + 1]);
        }
        self::assertSame('fps=1:start_time=0:round=up', $args[array_search('-vf', $args, true) + 1]);
    }

    /** @return iterable<string, array{?float, float, int, bool}> */
    public static function originSeekBoundaries(): iterable
    {
        yield 'zero origin before second frame' => [0.0, 0.1, 1, false];
        yield 'positive origin before second frame' => [4.0, 0.1, 1, false];
        yield 'fractional interval before second frame' => [4.0, 0.15, 1, false];
        yield 'equal first frame interval' => [4.0, 1 / 6, 1, true];
        yield 'later source seek' => [4.0, 0.1, 2, true];
        yield 'fractional interval later seek' => [4.0, 0.3, 1, true];
        yield 'no origin retains fast seek' => [null, 0.1, 1, true];
        yield 'fresh output stays unseeked' => [4.0, 0.1, 0, false];
    }

    #[DataProvider('audioProfiles')]
    public function testAnchoredAudioPadsItsClockAfterExistingProcessing(AudioProfile $profile, string $encoder): void
    {
        $filters = 'loudnorm=I=-16:TP=-1.5:LRA=11:measured_I=-21.0:measured_TP=-5.0:measured_LRA=2.0:measured_thresh=-31.0:offset=0.0:linear=true,aformat=channel_layouts=stereo';
        foreach ([0.0, 4.0] as $origin) {
            foreach ([0, 1] as $start) {
                $args = $this->encoder()->buildStreamArgs(VideoSourceInput::file('/source.mkv'), QualityTier::p720(), '', '/output',
                    startSegment: $start, audioProfile: $profile, audioFilters: $filters,
                    sourceFrameRate: 0.1, sourceTimestampOrigin: $origin);
                self::assertSame(($start === 0 ? '' : 'atrim=start=0,') . $filters . ',aresample=first_pts=0,apad=packet_size=1024',
                    $args[array_search('-af', $args, true) + 1]);
                self::assertSame($encoder, $args[array_search('-c:a', $args, true) + 1]);
                self::assertSame((string) $profile->sampleRate, $args[array_search('-ar', $args, true) + 1]);
            }
        }
    }

    public function testAnchoredAudioCreatesSilenceFilterWithEmptyChainAndOmitsItWithoutAudio(): void
    {
        $fresh = $this->encoder()->buildStreamArgs(VideoSourceInput::file('/source.mkv'), QualityTier::p720(), '', '/output',
            sourceFrameRate: 0.1, sourceTimestampOrigin: 0.0);
        self::assertSame('aresample=first_pts=0,apad=packet_size=1024', $fresh[array_search('-af', $fresh, true) + 1]);
        $seek = $this->encoder()->buildStreamArgs(VideoSourceInput::file('/source.mkv'), QualityTier::p720(), '', '/output',
            startSegment: 1, sourceFrameRate: 0.1, sourceTimestampOrigin: 4.0);
        self::assertSame('atrim=start=0,aresample=first_pts=0,apad=packet_size=1024', $seek[array_search('-af', $seek, true) + 1]);
        $videoOnly = $this->encoder()->buildStreamArgs(VideoSourceInput::file('/source.mkv'), QualityTier::p720(), '', '/output',
            startSegment: 1, audioFilters: 'aformat=channel_layouts=stereo', hasAudio: false,
            sourceFrameRate: 0.1, sourceTimestampOrigin: 4.0);
        self::assertNotContains('-af', $videoOnly);
        self::assertNotContains('-c:a', $videoOnly);
    }

    #[DataProvider('ordinaryAudioChains')]
    public function testOrdinaryAudioPadsLeadingSilenceWithoutAddingSourceOriginOptions(int $start, string $filters, bool $hasAudio): void
    {
        $args = $this->encoder()->buildStreamArgs(VideoSourceInput::file('/source.mov'), QualityTier::p720(), 'scale=-2:720', '/output',
            startSegment: $start, audioFilters: $filters, hasAudio: $hasAudio, sourceFrameRate: 25.0);
        if ($hasAudio) {
            self::assertContains('-shortest', $args);
            self::assertSame(($filters === '' ? '' : $filters . ',') . 'aresample=first_pts=0,apad=packet_size=1024',
                $args[array_search('-af', $args, true) + 1]);
            self::assertSame('aac', $args[array_search('-c:a', $args, true) + 1]);
            self::assertSame('48000', $args[array_search('-ar', $args, true) + 1]);
        } else {
            self::assertNotContains('-shortest', $args);
            self::assertNotContains('-af', $args);
            self::assertNotContains('-c:a', $args);
            self::assertNotContains('1:a:0', $args);
        }
        self::assertSame('scale=-2:720', $args[array_search('-vf', $args, true) + 1]);
        foreach (['-copyts', '-itsoffset', '-seek_timestamp', '-noaccurate_seek'] as $option) {
            self::assertNotContains($option, $args);
        }
        if ($start === 0) {
            self::assertNotContains('-ss', $args);
        } else {
            self::assertSame(sprintf('%.6f', $start * 6.0), $args[array_search('-ss', $args, true) + 1]);
        }
    }

    /** @return iterable<string, array{int, string, bool}> */
    public static function ordinaryAudioChains(): iterable
    {
        foreach ([0, 1, 2] as $start) {
            yield 'empty filters at segment ' . $start => [$start, '', true];
            yield 'profile filters at segment ' . $start => [$start, 'acompressor=ratio=6:threshold=-20dB,aformat=channel_layouts=stereo', true];
        }
        yield 'video only fresh' => [0, '', false];
        yield 'video only seek ignores audio chain' => [1, 'volume=0.5', false];
    }

    public function testAbsentOriginPreservesSparseArgumentsAndExplicitZeroDoesNot(): void
    {
        $encoder = $this->encoder();
        $args = $encoder->buildStreamArgs(VideoSourceInput::file('/source.mkv'), QualityTier::p720(), '', '/output', startSegment: 1, sourceFrameRate: 0.1);
        self::assertSame($args, $encoder->buildStreamArgs(VideoSourceInput::file('/source.mkv'), QualityTier::p720(), '', '/output',
            startSegment: 1, sourceFrameRate: 0.1, sourceTimestampOrigin: null));
        self::assertNotContains('-copyts', $args);
        self::assertNotContains('-itsoffset', self::inputArguments($args, 0));
        $audio = self::inputArguments($args, 1);
        self::assertNotContains('-ss', $audio);
        self::assertSame('-6.000000', $audio[array_search('-itsoffset', $audio, true) + 1]);
        self::assertNotContains('-seek_timestamp', $args);
        $zero = $encoder->buildStreamArgs(VideoSourceInput::file('/source.mkv'), QualityTier::p720(), '', '/output',
            startSegment: 1, sourceFrameRate: 0.1, sourceTimestampOrigin: 0.0);
        self::assertContains('-copyts', $zero);
        self::assertSame('-6.000000', $zero[array_search('-itsoffset', $zero, true) + 1]);
    }

    #[DataProvider('knownVideoEnds')]
    public function testKnownVideoEndPadsAndTrimsAudioInsteadOfShortest(?int $startSegment, string $audioEnd, string $prefix): void
    {
        foreach ([AudioProfile::streamingStereo(), AudioProfile::fromString('opus_stereo')] as $profile) {
            $args = $this->encoder()->buildStreamArgs(VideoSourceInput::file('/source.mkv'), QualityTier::p720(), '', '/output', $startSegment,
                audioProfile: $profile, sourceFrameRate: $prefix === '' ? 25.0 : 0.1, sourceDuration: 30.0);

            self::assertNotContains('-shortest', $args);
            self::assertSame('0', $args[array_search('-max_interleave_delta', $args, true) + 1]);
            self::assertLessThan(array_search('-f', $args, true), array_search('-max_interleave_delta', $args, true));
            self::assertSame($prefix . 'aresample=first_pts=0,apad=packet_size=1024:whole_dur=' . $audioEnd . ',atrim=end=' . $audioEnd,
                $args[array_search('-af', $args, true) + 1]);
        }
    }

    /** @return iterable<string, array{?int, string, string}> */
    public static function knownVideoEnds(): iterable
    {
        yield 'fresh' => [null, '30.000000', ''];
        yield 'seek' => [2, '18.000000', ''];
        yield 'sparse seek keeps its preroll trim' => [1, '24.000000', 'atrim=start=0,'];
    }

    /**
     * @param array<string, mixed> $format
     * @param array<string, mixed> $video
     */
    #[DataProvider('probedEnds')]
    public function testOnlyAVideoStreamEndReplacesShortest(array $format, array $video, bool $streamEnd): void
    {
        $probe = VideoProbeResult::fromProbeOutput(['format' => $format, 'streams' => [
            ['index' => 0, 'codec_type' => 'video', 'codec_name' => 'h264', 'time_base' => '1/12800', ...$video],
            ['index' => 1, 'codec_type' => 'audio', 'codec_name' => 'aac', 'duration' => '18.000000'],
        ]]);
        $args = $this->encoder()->buildStreamArgs(VideoSourceInput::file('/source'), QualityTier::p720(), '', '/output', sourceDuration: $probe->videoEnd ?? 0.0);
        $audioFilters = $args[array_search('-af', $args, true) + 1];

        self::assertSame($streamEnd ? 14.0 : 18.0, $probe->duration);
        self::assertSame(!$streamEnd, in_array('-shortest', $args, true));
        self::assertSame($streamEnd, str_contains($audioFilters, 'whole_dur=14.000000,atrim=end=14.000000'));
    }

    /** @return iterable<string, array{array<string, mixed>, array<string, mixed>, bool}> */
    public static function probedEnds(): iterable
    {
        $mov = ['format_name' => 'mov,mp4,m4a,3gp,3g2,mj2', 'start_time' => '0.000000', 'duration' => '18.000000'];
        $timing = ['start_pts' => 0, 'start_time' => '0.000000', 'duration_ts' => 179200, 'duration' => '14.000000'];
        yield 'MOV video stream timing' => [$mov, $timing, true];
        yield 'MOV without video stream timing uses the container' => [$mov, [], false];
        yield 'MPEG-TS container duration' => [['format_name' => 'mpegts', 'start_time' => '0.000000', 'duration' => '18.000000'], $timing, false];
        yield 'Matroska track duration tag' => [['format_name' => 'matroska,webm', 'start_time' => '0.000000', 'duration' => '18.000000'],
            ['tags' => ['DURATION' => '00:00:14.000000000']], true];
    }

    public function testVideoEndAtOrBeforeTheSeekFallsBackToShortest(): void
    {
        $args = $this->encoder()->buildStreamArgs(VideoSourceInput::file('/source.mkv'), QualityTier::p720(), '', '/output', 5, sourceDuration: 30.0);

        self::assertContains('-shortest', $args);
        self::assertSame('aresample=first_pts=0,apad=packet_size=1024', $args[array_search('-af', $args, true) + 1]);
    }

    public function testKnownVideoEndLeavesVideoOnlyEncodesAlone(): void
    {
        $args = $this->encoder()->buildStreamArgs(VideoSourceInput::file('/source.mkv'), QualityTier::p720(), '', '/output', hasAudio: false, sourceDuration: 30.0);

        self::assertSame($this->encoder()->buildStreamArgs(VideoSourceInput::file('/source.mkv'), QualityTier::p720(), '', '/output', hasAudio: false), $args);
    }

    #[DataProvider('invalidSourceDurations')]
    public function testInvalidSourceDurationIsRejected(float $duration): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->encoder()->buildStreamArgs(VideoSourceInput::file('/source.mkv'), QualityTier::p720(), '', '/output', sourceDuration: $duration);
    }

    /** @return iterable<string, array{float}> */
    public static function invalidSourceDurations(): iterable
    {
        yield 'negative' => [-1.0];
        yield 'infinity' => [INF];
        yield 'not a number' => [NAN];
    }

    #[DataProvider('invalidSourceOrigins')]
    public function testInvalidExplicitOriginIsRejected(float $origin): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->encoder()->buildStreamArgs(VideoSourceInput::file('/source.mkv'), QualityTier::p720(), '', '/output', sourceTimestampOrigin: $origin);
    }

    /** @return iterable<string, array{float}> */
    public static function invalidSourceOrigins(): iterable
    {
        yield 'negative' => [-1.0];
        yield 'infinity' => [INF];
        yield 'negative infinity' => [-INF];
        yield 'not a number' => [NAN];
    }

    public function testProbeFieldOrderEnablesDeinterlacing(): void
    {
        $probe = VideoProbeResult::fromProbeOutput([
            'streams' => [['codec_type' => 'video', 'field_order' => 'tt']],
        ]);
        self::assertStringStartsWith('yadif,', $this->encoder()->buildVideoFilters($probe, QualityTier::p720()));
    }

    public function testASourceQualityEncodeKeepsTheDeinterlacedFrameAndItsSampleAspectRatio(): void
    {
        $probe = VideoProbeResult::fromProbeOutput([
            'streams' => [['codec_type' => 'video', 'width' => 720, 'height' => 480, 'field_order' => 'tt']],
        ]);
        $tier = QualityTier::source(720, 480);
        $encoder = $this->encoder(codec: 'libx265');

        $filters = $encoder->buildVideoFilters($probe, $tier);
        $args = $encoder->buildStreamArgs(VideoSourceInput::file('/source.mkv'), $tier, $filters, '/output');

        self::assertSame('yadif', $filters, 'no scale filter, so the 720x480 frame keeps its sample aspect ratio');
        self::assertSame('yadif', $args[array_search('-vf', $args, true) + 1]);
        self::assertSame(['1180000', '1770000', '2361000'], [
            $args[array_search('-b:v', $args, true) + 1],
            $args[array_search('-maxrate', $args, true) + 1],
            $args[array_search('-bufsize', $args, true) + 1],
        ]);
        foreach ($args as $argument) {
            self::assertStringNotContainsString('scale', $argument);
            self::assertStringNotContainsString('setsar', $argument);
        }
        self::assertStringStartsWith('yadif,scale=854:480', $encoder->buildVideoFilters($probe, QualityTier::p480()), 'a tier scales the same frame');
    }

    public function testASourceQualityEncodeScalesOnlyAnOddFrameToEven(): void
    {
        $probe = VideoProbeResult::fromProbeOutput(['streams' => [['codec_type' => 'video', 'width' => 1919, 'height' => 1080]]]);

        self::assertSame('scale=1918:1080:flags=bicubic', $this->encoder()->buildVideoFilters($probe, QualityTier::source(1919, 1080)));
        self::assertSame('', $this->encoder(HardwareAccelerator::Nvenc, 'hevc_nvenc')->buildVideoFilters(
            VideoProbeResult::fromProbeOutput(['streams' => [['codec_type' => 'video', 'width' => 1920, 'height' => 1080]]]),
            QualityTier::source(1920, 1080),
        ), 'a hardware pipeline takes the decoded frame as it is');
    }

    public function testVideoOnlyProbeProducesNoAudioFilters(): void
    {
        $probe = VideoProbeResult::fromProbeOutput([
            'streams' => [['codec_type' => 'video']],
        ]);
        self::assertSame('', $this->encoder()->buildAudioFiltersForProfile($probe,
            AudioProfile::streamingStereo()));
    }

    public function testAStereoProfileLeavesAFrontCentrePairSourceToFfmpegsDownmix(): void
    {
        $probe = VideoProbeResult::fromProbeOutput([
            'streams' => [['codec_type' => 'audio', 'channels' => 8, 'channel_layout' => '7.1(wide)', 'sample_rate' => '48000']],
        ]);

        self::assertSame(
            'equalizer=f=2000:t=q:w=1:g=3.0,aformat=channel_layouts=stereo',
            $this->encoder()->buildAudioFiltersForProfile($probe, AudioProfile::streamingStereo()),
        );
    }

    public function testTheSelectedAacImplementationNamesTheEncoderAndDecodesOnlyAacSources(): void
    {
        foreach ([[AacImplementation::Bac, 'libbac'], [AacImplementation::FdkAac, 'libfdk_aac'], [AacImplementation::Ffmpeg, 'aac']] as [$implementation, $codec]) {
            $args = $this->encoder()->buildStreamArgs(VideoSourceInput::file('/source.mkv'), QualityTier::p720(), '', '/output',
                audioStreamIndex: 2, audioProfile: AudioProfile::streamingStereo(), aacImplementation: $implementation, sourceAudioCodec: 'aac');
            $decoder = array_search('-c:a:2', $args, true);
            self::assertNotFalse($decoder, $implementation->value);
            self::assertSame($codec, $args[$decoder + 1]);
            $inputs = array_keys($args, '-i', true);
            self::assertGreaterThan($inputs[0], $decoder, 'the decoder follows the video input');
            self::assertLessThan($inputs[1], $decoder, 'the decoder precedes the audio input');
            self::assertSame($codec, $args[array_search('-c:a', $args, true) + 1]);
            self::assertNotContains('-c:a:0', $args);
        }
    }

    #[DataProvider('undecodedSources')]
    public function testOnlyAnAacSourceGetsTheForcedDecoder(?string $sourceCodec): void
    {
        $args = $this->encoder()->buildStreamArgs(VideoSourceInput::file('/source.mkv'), QualityTier::p720(), '', '/output',
            audioProfile: AudioProfile::streamingStereo(), aacImplementation: AacImplementation::Bac, sourceAudioCodec: $sourceCodec);
        self::assertNotContains('-c:a:0', $args);
        self::assertSame('libbac', $args[array_search('-c:a', $args, true) + 1]);
    }

    /** @return iterable<string, array{?string}> */
    public static function undecodedSources(): iterable
    {
        yield 'LATM source keeps FFmpeg\'s own decoder' => ['aac_latm'];
        yield 'AC-3 source' => ['ac3'];
        yield 'unknown source codec' => [null];
    }

    public function testWithoutAnImplementationTheBuiltInEncoderIsNamedAndTheRestIsIdentical(): void
    {
        $builtIn = $this->encoder()->buildStreamArgs(VideoSourceInput::file('/source.mkv'), QualityTier::p720(), '', '/output',
            audioProfile: AudioProfile::streamingStereo(), sourceDuration: 14.0);
        $selected = $this->encoder()->buildStreamArgs(VideoSourceInput::file('/source.mkv'), QualityTier::p720(), '', '/output',
            audioProfile: AudioProfile::streamingStereo(), sourceDuration: 14.0, aacImplementation: AacImplementation::Bac, sourceAudioCodec: 'aac');
        self::assertSame('aac', $builtIn[array_search('-c:a', $builtIn, true) + 1]);
        $normalise = static function (array $args): array {
            $out = [];
            for ($i = 0; $i < count($args); $i++) {
                if ($args[$i] === '-c:a:0') { $i++; continue; }
                if ($args[$i] === '-c:a') { $out[] = '-c:a'; $out[] = 'CODEC'; $i++; continue; }
                $out[] = $args[$i];
            }
            return $out;
        };
        self::assertSame($normalise($builtIn), $normalise($selected));
        self::assertContains('aresample=first_pts=0,apad=packet_size=1024:whole_dur=14.000000,atrim=end=14.000000', $selected);
        self::assertContains('-max_interleave_delta', $selected);
    }

    public function testAnOpusProfileIgnoresTheAacImplementation(): void
    {
        $args = $this->encoder()->buildStreamArgs(VideoSourceInput::file('/source.mkv'), QualityTier::p720(), '', '/output',
            audioProfile: AudioProfile::opusStereo(), aacImplementation: AacImplementation::Bac, sourceAudioCodec: 'aac');
        self::assertSame('libopus', $args[array_search('-c:a', $args, true) + 1]);
        self::assertSame('libbac', $args[array_search('-c:a:0', $args, true) + 1], 'an AAC source is still decoded by the selected implementation');
    }
}
