<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transcode\Infrastructure\FFmpeg;

use App\Shared\Application\DTO\DeploymentProfile;
use App\Shared\Domain\ValueObject\DiscFormat;
use App\Shared\Domain\ValueObject\DiscTitle;
use App\Transcode\Application\Port\FFmpegPortInterface;
use App\Transcode\Application\Port\TranscodeStoragePortInterface;
use App\Transcode\Application\Service\MediaExecutionPolicy;
use App\Transcode\Domain\ValueObject\AudioProfile;
use App\Transcode\Domain\ValueObject\AudioStreamInfo;
use App\Transcode\Domain\ValueObject\EncoderProfile;
use App\Transcode\Domain\ValueObject\PresentationSelection;
use App\Transcode\Domain\ValueObject\QualityTier;
use App\Transcode\Domain\ValueObject\SubtitleBurnIn;
use App\Transcode\Domain\ValueObject\VideoProbeResult;
use App\Transcode\Infrastructure\FFmpeg\CopySegmentArguments;
use App\Transcode\Infrastructure\FFmpeg\EncodePresentationIdentity;
use App\Transcode\Infrastructure\FFmpeg\FFmpegArguments;
use App\Transcode\Infrastructure\FFmpeg\FFmpegInputKind;
use App\Transcode\Infrastructure\FFmpeg\FFprobeArguments;
use App\Transcode\Infrastructure\FFmpeg\SegmentEncoder;
use App\Transcode\Infrastructure\FFmpeg\VideoSourceInput;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Every input that opens a library video source carries the disc title's demuxer, title and protocol options. */
final class VideoSourceInputTest extends TestCase
{
    private const string FILE = '/library/Films/Heat (1995)/Heat.mkv';
    private const string DVD_FOLDER = '/library/Films/Heat (1995)/VIDEO_TS';
    private const string BLURAY_ROOT = '/library/Films/Heat (1995)';

    /** @return iterable<string, array{VideoSourceInput, list<string>}> */
    public static function sources(): iterable
    {
        yield 'media file' => [
            VideoSourceInput::file(self::FILE),
            ['-format_whitelist', 'mov,matroska,avi,asf', '-protocol_whitelist', 'file', '-i', self::FILE],
        ];
        yield 'DVD folder title' => [
            VideoSourceInput::disc(self::DVD_FOLDER, new DiscTitle(DiscFormat::Dvd, 3)),
            ['-format_whitelist', 'dvdvideo,mpeg', '-protocol_whitelist', 'file', '-f', 'dvdvideo', '-title', '3', '-i', self::DVD_FOLDER],
        ];
        yield 'DVD image title' => [
            VideoSourceInput::disc('/library/Films/heat.iso', new DiscTitle(DiscFormat::Dvd, 1)),
            ['-format_whitelist', 'dvdvideo,mpeg', '-protocol_whitelist', 'file', '-f', 'dvdvideo', '-title', '1', '-i', '/library/Films/heat.iso'],
        ];
        yield 'Blu-ray folder playlist' => [
            VideoSourceInput::disc(self::BLURAY_ROOT, new DiscTitle(DiscFormat::Bluray, 800)),
            ['-format_whitelist', 'mpegts', '-protocol_whitelist', 'file,bluray', '-playlist', '800', '-i', 'bluray:' . self::BLURAY_ROOT],
        ];
        yield 'Blu-ray image playlist zero' => [
            VideoSourceInput::disc('/library/Films/heat.iso', new DiscTitle(DiscFormat::Bluray, 0)),
            ['-format_whitelist', 'mpegts', '-protocol_whitelist', 'file,bluray', '-playlist', '0', '-i', 'bluray:/library/Films/heat.iso'],
        ];
    }

    /** @param list<string> $clause */
    #[DataProvider('sources')]
    public function testTheSourceClauseOpensTheSelectedTitle(VideoSourceInput $source, array $clause): void
    {
        self::assertSame($clause, FFmpegArguments::videoSourceClause($source));
    }

    public function testADiscKindNeverOpensWithoutItsTitleSelection(): void
    {
        foreach ([FFmpegInputKind::DvdTitle, FFmpegInputKind::BlurayPlaylist] as $kind) {
            try {
                FFmpegArguments::inputClause(self::DVD_FOLDER, $kind);
                self::fail('A disc kind opened without its title selection.');
            } catch (InvalidArgumentException) {
            }
        }
        $this->addToAssertionCount(1);
    }

    public function testAMediaFileOpensExactlyAsALibraryVideo(): void
    {
        self::assertSame(
            FFmpegArguments::inputClause(self::FILE, FFmpegInputKind::LibraryVideo),
            FFmpegArguments::videoSourceClause(VideoSourceInput::file(self::FILE)),
        );
    }

    /** @param list<string> $clause */
    #[DataProvider('sources')]
    public function testTheEncoderOpensTheTitleForTheVideoAndTheSecondAudioInput(VideoSourceInput $source, array $clause): void
    {
        $arguments = $this->encoder()->buildStreamArgs(
            $source,
            QualityTier::p720(),
            'scale=1280:720:flags=fast_bilinear',
            '/output',
            12,
            audioStreamIndex: 1,
            audioFilters: 'aformat=channel_layouts=stereo',
            sourceFrameRate: 29.97,
            sourceDuration: 5400.0,
        );

        $length = count($clause);
        self::assertSame([$clause, $clause], self::inputClauses($arguments, $length));
        $video = array_search('-i', $arguments, true);
        self::assertSame(['-ss', '72.000000'], array_slice($arguments, $video - $length, 2), 'The seek precedes the opened title');
        self::assertSame(['0:V:0', '1:a:1'], self::values($arguments, '-map'));
    }

    /** @param list<string> $clause */
    #[DataProvider('sources')]
    public function testAVideoOnlyEncodeOpensTheTitleOnce(VideoSourceInput $source, array $clause): void
    {
        $arguments = $this->encoder()->buildStreamArgs($source, QualityTier::p720(), '', '/output', hasAudio: false);
        $length = count($clause);

        self::assertSame([$clause], self::inputClauses($arguments, $length));
    }

    /** @param list<string> $clause */
    #[DataProvider('sources')]
    public function testTheProbesOpenTheTitle(VideoSourceInput $source, array $clause): void
    {
        $length = count($clause);
        $probe = FFprobeArguments::video($source);
        $packets = FFprobeArguments::videoPackets($source, 0, 10.0, 20.0);
        $subtitles = FFmpegArguments::subtitleExtraction($source, 2, '/output/subtitle.vtt.part');

        self::assertSame($clause, array_slice($probe, -$length));
        self::assertSame($clause, array_slice($packets, -$length));
        self::assertSame([$clause], self::inputClauses($subtitles, $length));
    }

    public function testAStreamCopyRefusesADiscTitle(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new CopySegmentArguments()->build(
            VideoSourceInput::disc(self::DVD_FOLDER, new DiscTitle(DiscFormat::Dvd, 1)),
            new PresentationSelection('copy', 'source-hash', 0, 1, 'mp4'),
            '/output',
        );
    }

    public function testASubtitleBurnInRefusesADiscTitle(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->encoder()->buildStreamArgs(
            VideoSourceInput::disc(self::DVD_FOLDER, new DiscTitle(DiscFormat::Dvd, 1)),
            QualityTier::p720(),
            '',
            '/output',
            subtitleBurnIn: new SubtitleBurnIn(self::DVD_FOLDER, true, 3),
        );
    }

    public function testThePresentationFingerprintFollowsTheTitleAndNotThePath(): void
    {
        $fingerprint = fn(VideoSourceInput $source): ?string => EncodePresentationIdentity::derive(
            $source,
            str_repeat('d', 64),
            $this->probe(),
            QualityTier::p720(),
            AudioProfile::streamingStereo(),
            ['en'],
            $this->encoder(),
        )->encodingFingerprint;
        $title = $fingerprint(VideoSourceInput::disc(self::DVD_FOLDER, new DiscTitle(DiscFormat::Dvd, 3)));

        self::assertSame($title, $fingerprint(VideoSourceInput::disc('/elsewhere/heat.iso', new DiscTitle(DiscFormat::Dvd, 3))));
        foreach ([
            VideoSourceInput::disc(self::DVD_FOLDER, new DiscTitle(DiscFormat::Dvd, 4)),
            VideoSourceInput::disc(self::BLURAY_ROOT, new DiscTitle(DiscFormat::Bluray, 3)),
            VideoSourceInput::file(self::DVD_FOLDER),
        ] as $other) {
            self::assertNotSame($title, $fingerprint($other));
        }
        self::assertSame(
            $fingerprint(VideoSourceInput::file(self::FILE)),
            $fingerprint(VideoSourceInput::file('/elsewhere/film.mkv')),
        );
    }

    /** @return iterable<string, array{string, string}> */
    public static function encoders(): iterable
    {
        yield 'libx265' => ['libx265', 'scale=640:360:flags=fast_bilinear'];
        yield 'libx264' => ['libx264', 'scale=640:360:flags=fast_bilinear'];
        yield 'NVENC' => ['h264_nvenc', 'scale_cuda=640:360'];
        yield 'VAAPI' => ['h264_vaapi', 'scale_vaapi=640:360'];
        yield 'QSV' => ['h264_qsv', 'scale_qsv=640:360'];
    }

    /**
     * An anamorphic DVD title keeps its display aspect ratio through its signalled sample aspect
     * ratio: each scaler sets the output SAR from the input SAR and the size change, so nothing in
     * the chain may override it or square the pixels.
     */
    #[DataProvider('encoders')]
    public function testAnAnamorphicTitleKeepsItsSampleAspectThroughTheEncode(string $encoder, string $scale): void
    {
        $segments = new SegmentEncoder(
            new MediaExecutionPolicy(new DeploymentProfile()),
            $this->createStub(FFmpegPortInterface::class),
            $this->createStub(TranscodeStoragePortInterface::class),
            EncoderProfile::fromEncoderName($encoder),
        );
        $filters = $segments->buildVideoFilters($this->probe(), QualityTier::p360());
        $arguments = $segments->buildStreamArgs(
            VideoSourceInput::disc(self::DVD_FOLDER, new DiscTitle(DiscFormat::Dvd, 1)),
            QualityTier::p360(),
            $filters,
            '/output',
        );

        $chain = explode(',', $filters);
        $overrides = array_filter(
            [...$chain, ...$arguments],
            static fn(string $item): bool => preg_match('/^-aspect$|setsar|setdar|(?:^|[:=])s?ar=|force_original_aspect_ratio/', $item) === 1,
        );

        self::assertSame($scale, array_last($chain), 'The scaler is given the tier size and derives the output SAR itself.');
        self::assertSame([], array_values($overrides));
    }

    /**
     * Each `-i` with the options that open it, from its format whitelist on.
     *
     * @param list<string> $arguments
     * @return list<list<string>>
     */
    private static function inputClauses(array $arguments, int $length): array
    {
        $clauses = [];
        foreach (array_keys($arguments, '-i', true) as $index) {
            $clauses[] = array_slice($arguments, $index - $length + 2, $length);
        }

        return $clauses;
    }

    /**
     * @param list<string> $arguments
     * @return list<string>
     */
    private static function values(array $arguments, string $option): array
    {
        return array_map(static fn(int $index): string => $arguments[$index + 1], array_keys($arguments, $option, true));
    }

    private function encoder(): SegmentEncoder
    {
        return new SegmentEncoder(
            new MediaExecutionPolicy(new DeploymentProfile()),
            $this->createStub(FFmpegPortInterface::class),
            $this->createStub(TranscodeStoragePortInterface::class),
            EncoderProfile::software('libx264'),
        );
    }

    private function probe(): VideoProbeResult
    {
        return new VideoProbeResult(
            5400.0,
            720,
            480,
            29.97,
            null,
            null,
            'yuv420p',
            6000000,
            'mpeg2video',
            6,
            'ac3',
            48000,
            true,
            [new AudioStreamInfo('en', 'ac3', 6, 48000, 448000, 'English', true, '5.1(side)', 1)],
            containerFormat: 'dvdvideo',
            videoStreamIndex: 0,
        );
    }
}
