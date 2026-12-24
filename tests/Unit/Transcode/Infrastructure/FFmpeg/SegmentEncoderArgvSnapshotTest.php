<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transcode\Infrastructure\FFmpeg;

use App\Shared\Application\DTO\DeploymentProfile;
use App\Shared\Domain\ValueObject\DiscFormat;
use App\Shared\Domain\ValueObject\DiscTitle;
use App\Transcode\Application\Service\MediaExecutionPolicy;
use App\Transcode\Domain\ValueObject\AacImplementation;
use App\Transcode\Domain\ValueObject\AudioProfile;
use App\Transcode\Domain\ValueObject\AudioStreamInfo;
use App\Transcode\Domain\ValueObject\ColorSpace;
use App\Transcode\Domain\ValueObject\EncoderProfile;
use App\Transcode\Domain\ValueObject\QualityTier;
use App\Transcode\Domain\ValueObject\SubtitleBurnIn;
use App\Transcode\Domain\ValueObject\VideoProbeResult;
use App\Transcode\Infrastructure\FFmpeg\SegmentEncoder;
use App\Transcode\Infrastructure\FFmpeg\VideoSourceInput;
use Closure;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Holds the streaming command to the argv recorded in the snapshot, for every encoder family,
 * tier and colour case and for the source openings the command supports: seeks, timestamp origins,
 * sparse video, audio corrections, disc titles and burned-in subtitles. A change that alters a
 * live encode's command fails here, and the snapshot changes only on purpose.
 *
 * record() rewrites the snapshot from the current command builder:
 * `php -r 'require "vendor/autoload.php"; App\Tests\Unit\Transcode\Infrastructure\FFmpeg\SegmentEncoderArgvSnapshotTest::record();'`
 */
final class SegmentEncoderArgvSnapshotTest extends TestCase
{
    public const string SNAPSHOT = __DIR__ . '/../../../../Fixtures/Transcode/stream-argv-snapshot.json';

    private const array ENCODERS = [
        'libx264', 'libx265', 'libsvtav1', 'libvvenc',
        'h264_nvenc', 'hevc_nvenc',
        'h264_vaapi', 'hevc_vaapi',
        'h264_qsv', 'hevc_qsv',
        'h264_amf', 'hevc_amf',
        'h264_videotoolbox', 'hevc_videotoolbox',
    ];

    private const string DVD_FOLDER = '/library/Films/Heat (1995)/VIDEO_TS';

    private const string BLURAY_ROOT = '/library/Films/Heat (1995)';

    #[DataProvider('cases')]
    public function testTheStreamingCommandMatchesItsSnapshot(string $case): void
    {
        $snapshot = self::snapshot();

        self::assertArrayHasKey($case, $snapshot, 'Every case has a recorded command.');
        self::assertSame($snapshot[$case], self::commands()[$case]());
    }

    public function testTheSnapshotRecordsNoCaseThatNoLongerExists(): void
    {
        self::assertSame(array_keys(self::commands()), array_keys(self::snapshot()));
    }

    /** @return iterable<string, array{string}> */
    public static function cases(): iterable
    {
        foreach (array_keys(self::commands()) as $case) {
            yield $case => [$case];
        }
    }

    /** @return array<string, Closure(): list<string>> */
    public static function commands(): array
    {
        $commands = [];
        $tiers = ['360p' => QualityTier::p360(), '1080p' => QualityTier::p1080(), '4K' => QualityTier::p4K(), 'source' => null];
        $pictures = ['SDR' => null, 'PQ' => ColorSpace::bt2020Pq(), 'HLG' => ColorSpace::bt2020Hlg()];
        foreach (self::ENCODERS as $encoder) {
            foreach ($tiers as $tierName => $tier) {
                foreach ($pictures as $pictureName => $colorSpace) {
                    $commands[sprintf('%s %s %s', $encoder, $tierName, $pictureName)] = static fn (): array => self::stream(
                        $encoder,
                        self::probe($colorSpace),
                        $tier,
                    );
                }
            }
        }
        foreach (['libx265', 'libx264', 'hevc_vaapi', 'h264_nvenc'] as $encoder) {
            foreach (self::openings() as $name => $opening) {
                $commands[sprintf('%s %s', $encoder, $name)] = static fn (): array => $opening($encoder);
            }
        }

        return $commands;
    }

    /** @return array<string, Closure(string): list<string>> */
    private static function openings(): array
    {
        $dvd = VideoSourceInput::disc(self::DVD_FOLDER, new DiscTitle(DiscFormat::Dvd, 2), [0.0, 250.0, 600.0], [
            ['search' => 0.0, 'start' => 0.1],
            ['search' => 30.0, 'start' => 31.5],
            ['search' => 60.0, 'start' => 62.25],
        ]);
        $bluray = VideoSourceInput::disc(self::BLURAY_ROOT, new DiscTitle(DiscFormat::Bluray, 800), [], [
            ['offset' => 768, 'start' => 0.0],
            ['offset' => 178007424, 'start' => 53.05],
            ['offset' => 398652480, 'start' => 119.115378],
        ], 1.006933);
        $plainBluray = VideoSourceInput::disc(self::BLURAY_ROOT, new DiscTitle(DiscFormat::Bluray, 801));
        $sdr = self::probe(null);

        return [
            'seek' => static fn (string $encoder): array => self::stream($encoder, $sdr, null, startSegment: 3, sourceFrameRate: 23.976),
            'anchored seek' => static fn (string $encoder): array => self::stream($encoder, $sdr, null, startSegment: 3, sourceFrameRate: 25.0, sourceTimestampOrigin: 4.0),
            'sparse fresh' => static fn (string $encoder): array => self::stream($encoder, $sdr, null, sourceFrameRate: 0.1),
            'sparse anchored seek' => static fn (string $encoder): array => self::stream($encoder, $sdr, null, startSegment: 4, sourceFrameRate: 0.1, sourceTimestampOrigin: 4.0),
            'sparse unanchored seek' => static fn (string $encoder): array => self::stream($encoder, $sdr, null, startSegment: 1, sourceFrameRate: 0.1),
            'audio later' => static fn (string $encoder): array => self::stream($encoder, $sdr, null, startSegment: 2, sourceFrameRate: 24.0, audioOffsetMs: 750),
            'audio earlier' => static fn (string $encoder): array => self::stream($encoder, $sdr, null, startSegment: 2, sourceFrameRate: 24.0, audioOffsetMs: -750),
            'audio earlier from the start' => static fn (string $encoder): array => self::stream($encoder, $sdr, null, audioOffsetMs: -750),
            'video only' => static fn (string $encoder): array => self::stream($encoder, $sdr, null, startSegment: 2, hasAudio: false),
            'known end' => static fn (string $encoder): array => self::stream($encoder, $sdr, null, startSegment: 2, sourceDuration: 5400.5),
            'AAC decoder' => static fn (string $encoder): array => self::stream($encoder, $sdr, null, audioStreamIndex: 1, aacImplementation: AacImplementation::FdkAac, sourceAudioCodec: 'aac'),
            'surround' => static fn (string $encoder): array => self::stream($encoder, $sdr, null, audioProfile: AudioProfile::streaming51()),
            'interlaced' => static fn (string $encoder): array => self::stream($encoder, self::probe(null, true), QualityTier::p720()),
            'bitrate multiplier' => static fn (string $encoder): array => self::stream($encoder, $sdr, QualityTier::p1080(), multiplier: 1.5),
            'text burn-in' => static fn (string $encoder): array => self::stream($encoder, $sdr, null, startSegment: 2, subtitleBurnIn: new SubtitleBurnIn('/cache/subtitles/en.ass', fontsDirectory: '/cache/fonts', offsetMs: 250)),
            'bitmap burn-in' => static fn (string $encoder): array => self::stream($encoder, $sdr, null, startSegment: 10, subtitleBurnIn: new SubtitleBurnIn('/library/Films/Heat.mkv', true, 4, offsetMs: -500)),
            'DVD from the start' => static fn (string $encoder): array => self::stream($encoder, $sdr, null, source: $dvd),
            'DVD past an entry point' => static fn (string $encoder): array => self::stream($encoder, $sdr, null, source: $dvd, startSegment: 10, sourceFrameRate: 29.97),
            'DVD past a chapter' => static fn (string $encoder): array => self::stream($encoder, $sdr, null, source: $dvd, startSegment: 50, sourceFrameRate: 29.97, audioOffsetMs: 300),
            'DVD bitmap burn-in' => static fn (string $encoder): array => self::stream($encoder, $sdr, null, source: $dvd, startSegment: 10, subtitleBurnIn: new SubtitleBurnIn(self::DVD_FOLDER, true, 4, offsetMs: 1500, coversFrame: true)),
            'Blu-ray entered by offset' => static fn (string $encoder): array => self::stream($encoder, $sdr, null, source: $bluray, startSegment: 10, sourceStartTime: 600.0, audioOffsetMs: -200),
            'Blu-ray time seek' => static fn (string $encoder): array => self::stream($encoder, $sdr, null, source: $plainBluray, startSegment: 12),
            'Blu-ray bitmap burn-in' => static fn (string $encoder): array => self::stream($encoder, $sdr, null, source: $bluray, startSegment: 10, sourceStartTime: 600.0, subtitleBurnIn: new SubtitleBurnIn(self::BLURAY_ROOT, true, 5)),
        ];
    }

    /** @return list<string> */
    private static function stream(
        string $encoder,
        VideoProbeResult $probe,
        ?QualityTier $tier,
        ?VideoSourceInput $source = null,
        ?int $startSegment = null,
        int $audioStreamIndex = 0,
        ?AudioProfile $audioProfile = null,
        bool $hasAudio = true,
        float $sourceFrameRate = 0.0,
        ?float $sourceTimestampOrigin = null,
        float $sourceDuration = 0.0,
        ?AacImplementation $aacImplementation = null,
        ?string $sourceAudioCodec = null,
        int $audioOffsetMs = 0,
        ?SubtitleBurnIn $subtitleBurnIn = null,
        ?float $sourceStartTime = null,
        float $multiplier = 1.0,
    ): array {
        $profile = EncoderProfile::fromEncoderName($encoder, str_contains($encoder, 'nvenc') ? '' : '/dev/dri/renderD128');
        $segmentEncoder = new SegmentEncoder(new MediaExecutionPolicy(new DeploymentProfile()), $profile, $multiplier, '/usr/local/bin/ffmpeg');
        $tier ??= QualityTier::source($probe->width, $probe->height);
        $audioProfile ??= AudioProfile::streamingStereo();

        return $segmentEncoder->buildStreamArgs(
            $source ?? VideoSourceInput::file('/library/Films/Heat.mkv'),
            $tier,
            $segmentEncoder->forSource($subtitleBurnIn !== null, turned: false)->buildVideoFilters($probe, $tier),
            '/cache/transcode/heat',
            $startSegment,
            0,
            $audioStreamIndex,
            $audioProfile,
            $hasAudio ? $segmentEncoder->buildAudioFiltersForProfile($probe, $audioProfile) : '',
            $hasAudio,
            $sourceFrameRate,
            $sourceTimestampOrigin,
            $sourceDuration,
            $aacImplementation,
            $sourceAudioCodec,
            $audioOffsetMs,
            $subtitleBurnIn,
            $sourceStartTime,
            $probe->frame(),
        );
    }

    private static function probe(?ColorSpace $colorSpace, bool $interlaced = false): VideoProbeResult
    {
        $hdr = $colorSpace !== null;

        return new VideoProbeResult(
            5400.5,
            $hdr ? 3840 : 1920,
            $hdr ? 2160 : 1080,
            23.976,
            $colorSpace,
            'tv',
            $hdr ? 'yuv420p10le' : 'yuv420p',
            $hdr ? 40_000_000 : 8_000_000,
            'hevc',
            6,
            'ac3',
            48000,
            $interlaced,
            [
                new AudioStreamInfo('en', 'ac3', 6, 48000, 640_000, 'English', true, '5.1(side)', 1),
                new AudioStreamInfo('da', 'aac', 2, 48000, 192_000, 'Dansk', false, 'stereo', 2),
            ],
        );
    }

    /** @return array<string, list<string>> */
    private static function snapshot(): array
    {
        /** @var array<string, list<string>> */
        return json_decode((string) file_get_contents(self::SNAPSHOT), true, flags: JSON_THROW_ON_ERROR);
    }

    /** Writes the commands the builder makes now as the snapshot, one case to a line. */
    public static function record(): void
    {
        $lines = [];
        foreach (self::commands() as $case => $command) {
            $lines[] = sprintf('  %s: %s', self::json($case), self::json($command()));
        }
        file_put_contents(self::SNAPSHOT, "{\n" . implode(",\n", $lines) . "\n}\n");
    }

    /** @param string|list<string> $value */
    private static function json(string|array $value): string
    {
        return json_encode($value, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }
}
