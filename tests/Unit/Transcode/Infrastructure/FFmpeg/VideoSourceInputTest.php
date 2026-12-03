<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transcode\Infrastructure\FFmpeg;

use App\Catalog\Application\Dto\VideoSourceMetadata;
use App\Shared\Application\DTO\DeploymentProfile;
use App\Shared\Domain\Model\Uuid;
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
    private const string DVD_IMAGE = '/library/Films/Heat (1995)/Heat.iso';
    /** Where three time searches land; a search counts nominal time code seconds. */
    private const array ENTRY_POINTS = [
        ['search' => 0.0, 'start' => 0.1],
        ['search' => 30.0, 'start' => 31.5],
        ['search' => 60.0, 'start' => 62.25],
    ];
    /** Byte offsets of three keyframes in a Blu-ray playlist's stream, as the disc reader lists them. */
    private const array BLURAY_ENTRY_POINTS = [
        ['offset' => 768, 'start' => 0.0],
        ['offset' => 178007424, 'start' => 53.05],
        ['offset' => 398652480, 'start' => 119.115378],
    ];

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

    /** @return iterable<string, array{VideoSourceInput, list<string>}> */
    public static function demuxerSeekedSources(): iterable
    {
        foreach (self::sources() as $name => $source) {
            if (!$source[0]->isDvdTitle()) {
                yield $name => $source;
            }
        }
    }

    /** @param list<string> $clause */
    #[DataProvider('demuxerSeekedSources')]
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

    /**
     * The start 3,798 s lies in chapter 16. Both inputs enter the title at that chapter, whose first
     * frame is time zero; their filters drop the chapter before the start and move the start to
     * zero, and neither input seeks.
     */
    public function testADvdSeekEntersBothInputsAtTheChapterThatHoldsTheStart(): void
    {
        $arguments = $this->encoder()->buildStreamArgs(
            self::chapteredTitle(),
            QualityTier::p360(),
            'scale=640:360:flags=fast_bilinear',
            '/output',
            633,
            audioFilters: 'aformat=channel_layouts=stereo',
            sourceFrameRate: 29.97,
        );
        $clause = self::dvdClause(1, 16, self::DVD_IMAGE);

        self::assertSame([$clause, $clause], self::openings($arguments, $clause));
        self::assertNotContains('-ss', $arguments);
        self::assertNotContains('-itsoffset', $arguments);
        self::assertSame(['trim=start=147.850000,setpts=PTS-147.850000/TB,scale=640:360:flags=fast_bilinear'], self::values($arguments, '-vf'));
        self::assertSame(
            ['atrim=start=147.850000,asetpts=PTS-147.850000/TB,aformat=channel_layouts=stereo,aresample=first_pts=0,apad=packet_size=1024'],
            self::values($arguments, '-af'),
        );
    }

    /** @return iterable<string, array{int, int, string, string}> */
    public static function dvdStarts(): iterable
    {
        yield 'inside the first chapter' => [1, 1, 'trim=start=6.000000,setpts=PTS-6.000000/TB', 'atrim=start=6.000000,asetpts=PTS-6.000000/TB'];
        yield 'on a chapter start' => [2, 2, 'trim=start=0.000000', 'atrim=start=0.000000'];
        yield 'past the last chapter start' => [1000, 3, 'trim=start=5880.000000,setpts=PTS-5880.000000/TB', 'atrim=start=5880.000000,asetpts=PTS-5880.000000/TB'];
    }

    /** Chapter 2 starts at 12 s and chapter 3 at 120 s; a segment lasts 6 s. */
    #[DataProvider('dvdStarts')]
    public function testADvdSeekMovesTheStartOfTheEnteredChapterToZero(int $segment, int $chapter, string $videoLead, string $audioLead): void
    {
        $source = VideoSourceInput::disc(self::DVD_FOLDER, new DiscTitle(DiscFormat::Dvd, 2), [0.0, 12.0, 120.0]);
        $arguments = $this->encoder()->buildStreamArgs($source, QualityTier::p360(), '', '/output', $segment);
        $clause = self::dvdClause(2, $chapter, self::DVD_FOLDER);

        self::assertSame([$clause, $clause], self::openings($arguments, $clause));
        self::assertNotContains('-ss', $arguments);
        self::assertSame([$videoLead], self::values($arguments, '-vf'));
        self::assertStringStartsWith($audioLead . ',aresample=first_pts=0', self::values($arguments, '-af')[0]);
    }

    public function testADvdTitleFromItsStartOpensWithoutAnEntryChapterOrLead(): void
    {
        $arguments = $this->encoder()->buildStreamArgs(self::chapteredTitle(), QualityTier::p360(), 'scale=640:360:flags=fast_bilinear', '/output', 0);
        $clause = self::dvdClause(1, 1, self::DVD_IMAGE);

        self::assertSame([$clause, $clause], self::openings($arguments, $clause));
        self::assertNotContains('-itsoffset', $arguments);
        self::assertNotContains('-ss', $arguments);
        self::assertSame(['scale=640:360:flags=fast_bilinear'], self::values($arguments, '-vf'));
        self::assertStringStartsWith('aresample=first_pts=0', self::values($arguments, '-af')[0]);
    }

    /**
     * A delayed track reads audio from before the video start, and an advanced one from after it.
     * The audio input enters the chapter that holds its own start, and audio read from before the
     * title start is moved later, leaving the leading silence to the resampler.
     *
     * @return iterable<string, array{int, int, int, string}>
     */
    public static function dvdAudioCorrections(): iterable
    {
        yield 'delayed at a seek' => [3, 8000, 1, 'atrim=start=10.000000,asetpts=PTS-10.000000/TB'];
        yield 'advanced at a seek' => [1, -8000, 2, 'atrim=start=2.000000,asetpts=PTS-2.000000/TB'];
        yield 'advanced from the title start' => [0, -5000, 1, 'atrim=start=5.000000,asetpts=PTS-5.000000/TB'];
        yield 'delayed past the title start' => [1, 8000, 1, 'asetpts=PTS+2.000000/TB'];
    }

    #[DataProvider('dvdAudioCorrections')]
    public function testADvdAudioCorrectionEntersTheAudioInputAtItsOwnChapter(int $segment, int $audioOffsetMs, int $chapter, string $lead): void
    {
        $source = VideoSourceInput::disc(self::DVD_FOLDER, new DiscTitle(DiscFormat::Dvd, 2), [0.0, 12.0, 120.0]);
        $arguments = $this->encoder()->buildStreamArgs($source, QualityTier::p360(), '', '/output', $segment, audioOffsetMs: $audioOffsetMs);
        $clause = self::dvdClause(2, $chapter, self::DVD_FOLDER);

        self::assertSame($clause, self::openings($arguments, $clause)[1]);
        self::assertNotContains('-ss', $arguments);
        self::assertNotContains('-itsoffset', $arguments);
        self::assertStringStartsWith($lead . ',aresample=first_pts=0', self::values($arguments, '-af')[0]);
    }

    public function testOnlyADvdTitleEntersAtAChapter(): void
    {
        $title = self::chapteredTitle();

        self::assertSame([1, 0.0], $title->entryChapterAt(0.0));
        self::assertSame([16, 3650.15], $title->entryChapterAt(3820.499999));
        self::assertSame([17, 3820.5], $title->entryChapterAt(3820.5));
        self::assertSame([1, 0.0], VideoSourceInput::disc(self::DVD_FOLDER, new DiscTitle(DiscFormat::Dvd, 1))->entryChapterAt(500.0));
        $starts = array_map(static fn(int $index): float => $index * 10.0, range(0, 117));
        self::assertSame([99, 980.0], VideoSourceInput::disc(self::DVD_FOLDER, new DiscTitle(DiscFormat::Dvd, 1), $starts)->entryChapterAt(1150.0), 'The demuxer enters at most chapter 99.');
        self::assertSame($title->chapterStarts, $title->at('/source')->chapterStarts);
        self::assertSame([], VideoSourceInput::disc(self::BLURAY_ROOT, new DiscTitle(DiscFormat::Bluray, 800), [0.0, 60.0])->chapterStarts);

        foreach ([
            static fn(): array => FFmpegArguments::videoSourceClause(VideoSourceInput::file(self::FILE), 2),
            static fn(): array => FFmpegArguments::videoSourceClause(VideoSourceInput::disc(self::BLURAY_ROOT, new DiscTitle(DiscFormat::Bluray, 800)), 2),
            static fn(): array => FFmpegArguments::videoSourceClause($title, 0),
            static fn(): VideoSourceInput => VideoSourceInput::disc(self::DVD_FOLDER, new DiscTitle(DiscFormat::Dvd, 1), [0.0, 60.0, 30.0]),
            static fn(): VideoSourceInput => VideoSourceInput::disc(self::DVD_FOLDER, new DiscTitle(DiscFormat::Dvd, 1), [1.0, 60.0]),
            static fn(): VideoSourceInput => VideoSourceInput::disc(self::DVD_FOLDER, new DiscTitle(DiscFormat::Dvd, 1), [0.0, INF]),
        ] as $invalid) {
            try {
                $invalid();
                self::fail('An invalid chapter entry was accepted.');
            } catch (InvalidArgumentException) {
            }
        }
    }

    public function testTheCatalogSourceCarriesWhatEachDiscFormatEntersBy(): void
    {
        $metadata = static fn(DiscTitle $title, array $entryPoints, ?float $keyframeGap = null): VideoSourceMetadata => new VideoSourceMetadata(
            new Uuid(),
            '123456789012345678901',
            self::DVD_FOLDER,
            'VIDEO_TS',
            0,
            'application/octet-stream',
            str_repeat('d', 64),
            'dvdvideo',
            'mpeg2video',
            0,
            [],
            720,
            480,
            29.97,
            600.0,
            discTitle: $title,
            chapterStarts: [0.0, 120.5],
            entryPoints: $entryPoints,
            keyframeGap: $keyframeGap,
        );
        $dvd = VideoSourceInput::of($metadata(new DiscTitle(DiscFormat::Dvd, 1), self::ENTRY_POINTS));
        $bluray = VideoSourceInput::of($metadata(new DiscTitle(DiscFormat::Bluray, 800), self::BLURAY_ENTRY_POINTS, 1.006933));
        $unlisted = VideoSourceInput::of($metadata(new DiscTitle(DiscFormat::Bluray, 800), []));

        self::assertSame([0.0, 120.5], $dvd->chapterStarts);
        self::assertSame(self::ENTRY_POINTS, $dvd->entryPoints);
        self::assertSame([[], [], [], null], [$dvd->blurayEntryPoints, $bluray->chapterStarts, $bluray->entryPoints, $dvd->keyframeGap]);
        self::assertSame([self::BLURAY_ENTRY_POINTS, 1.006933], [$bluray->blurayEntryPoints, $bluray->keyframeGap]);
        self::assertTrue($bluray->entersByOffset());
        self::assertSame([false, false], [$unlisted->entersByOffset(), $dvd->entersByOffset()]);

        foreach ([
            static fn(): VideoSourceInput => VideoSourceInput::of($metadata(new DiscTitle(DiscFormat::Bluray, 800), self::ENTRY_POINTS, 1.0)),
            static fn(): VideoSourceInput => VideoSourceInput::of($metadata(new DiscTitle(DiscFormat::Dvd, 1), self::BLURAY_ENTRY_POINTS)),
            static fn(): VideoSourceInput => VideoSourceInput::of($metadata(new DiscTitle(DiscFormat::Bluray, 800), self::BLURAY_ENTRY_POINTS)),
            static fn(): VideoSourceInput => VideoSourceInput::of($metadata(new DiscTitle(DiscFormat::Bluray, 800), [], 1.0)),
            static fn(): VideoSourceInput => VideoSourceInput::of($metadata(new DiscTitle(DiscFormat::Bluray, 800), self::BLURAY_ENTRY_POINTS, 0.0)),
        ] as $invalid) {
            try {
                $invalid();
                self::fail('A disc title accepted entry points of another format or without its keyframe gap.');
            } catch (InvalidArgumentException) {
            }
        }
    }

    /**
     * A Blu-ray title is read from the latest entry point a second or more before a position, or from its
     * start when none is that early.
     */
    public function testABlurayTitleIsEnteredAtTheLatestEntryPointASecondBeforeThePosition(): void
    {
        $title = self::blurayEntryPointTitle();

        self::assertNull($title->blurayEntryBefore(0.0));
        self::assertNull($title->blurayEntryBefore(0.999));
        self::assertSame(self::BLURAY_ENTRY_POINTS[0], $title->blurayEntryBefore(1.0));
        self::assertSame(self::BLURAY_ENTRY_POINTS[0], $title->blurayEntryBefore(54.0));
        self::assertSame(self::BLURAY_ENTRY_POINTS[1], $title->blurayEntryBefore(54.1));
        self::assertSame(self::BLURAY_ENTRY_POINTS[2], $title->blurayEntryBefore(5400.0));
        self::assertNull(VideoSourceInput::disc(self::BLURAY_ROOT, new DiscTitle(DiscFormat::Bluray, 800))->blurayEntryBefore(60.0));

        foreach ([
            [['offset' => 768, 'start' => 0.0], ['offset' => 768, 'start' => 4.0]],
            [['offset' => 768, 'start' => 4.0], ['offset' => 13403712, 'start' => 4.0]],
            [['offset' => -192, 'start' => 0.0]],
            [['offset' => 768, 'start' => NAN]],
        ] as $points) {
            try {
                VideoSourceInput::disc(self::BLURAY_ROOT, new DiscTitle(DiscFormat::Bluray, 800), [], $points, 1.0);
                self::fail('Entry points out of order were accepted.');
            } catch (InvalidArgumentException) {
            }
        }
    }

    /**
     * Segment 10 starts at 60 s on a title whose clock starts at 600 s. The video input reads from the
     * entry point at 53.05 s and the audio input, corrected 1.5 s later, from the one before 58.5 s;
     * both keep the title's clock moved so that 660 s plays at zero, and trims drop what precedes it.
     */
    public function testABlurayTitleWithEntryPointsIsEnteredByOffsetOnItsOwnClock(): void
    {
        $arguments = $this->encoder()->buildStreamArgs(
            self::blurayEntryPointTitle(), QualityTier::p720(), 'scale=1280:720', '/output', 10,
            audioOffsetMs: 1500, sourceDuration: 120.0, sourceStartTime: 600.0,
        );
        $clause = ['-format_whitelist', 'mpegts', '-protocol_whitelist', 'file,bluray', '-playlist', '800', '-i', 'bluray:' . self::BLURAY_ROOT];
        $video = ['-copyts', '-itsoffset', '-660.000000', '-skip_initial_bytes', '178007424', ...$clause];
        $audio = ['-itsoffset', '-658.500000', '-skip_initial_bytes', '178007424', ...$clause];

        self::assertSame($video, self::openings($arguments, $video)[0]);
        self::assertSame($audio, self::openings($arguments, $audio)[1]);
        self::assertNotContains('-ss', $arguments);
        self::assertSame(['trim=start=0,scale=1280:720'], self::values($arguments, '-vf'));
        self::assertStringStartsWith('atrim=start=0.000000,aresample=first_pts=0', self::values($arguments, '-af')[0]);
    }

    /** From its start, or without entry points or a known start time, a Blu-ray title opens as before. */
    public function testABlurayTitleSeeksByTimeWithoutEntryPointsOrStartTime(): void
    {
        $clause = ['-format_whitelist', 'mpegts', '-protocol_whitelist', 'file,bluray', '-playlist', '800', '-i', 'bluray:' . self::BLURAY_ROOT];
        $length = count($clause);
        foreach ([
            [self::blurayEntryPointTitle(), null, 600.0],
            [self::blurayEntryPointTitle(), 10, null],
            [VideoSourceInput::disc(self::BLURAY_ROOT, new DiscTitle(DiscFormat::Bluray, 800)), 10, 600.0],
        ] as [$source, $segment, $startTime]) {
            $arguments = $this->encoder()->buildStreamArgs($source, QualityTier::p720(), '', '/output', $segment, sourceStartTime: $startTime);

            self::assertSame([$clause, $clause], self::inputClauses($arguments, $length));
            self::assertNotContains('-copyts', $arguments);
            self::assertNotContains('-skip_initial_bytes', $arguments);
            self::assertSame($segment === null ? [] : ['60.000000', '60.000000'], self::values($arguments, '-ss'));
        }
    }

    /**
     * The title's first keyframe plays 0.1 s after its start, so a title entered at its start is moved
     * later by that much; a later entry point names the time search that lands on it.
     *
     * @return iterable<string, array{int, int, list<string>, list<string>, int, string, string}>
     */
    public static function dvdEntryPoints(): iterable
    {
        yield 'from the title start' => [0, 0, [], [], 1, 'setpts=PTS+0.100000/TB', 'asetpts=PTS+0.100000/TB'];
        yield 'inside the first entry' => [1, 0, [], [], 1, 'trim=start=5.900000,setpts=PTS-5.900000/TB', 'atrim=start=5.900000,asetpts=PTS-5.900000/TB'];
        yield 'past an entry point' => [10, 0, ['-ss', '30.000000'], ['-ss', '30.000000'], 1, 'trim=start=28.500000,setpts=PTS-28.500000/TB', 'atrim=start=28.500000,asetpts=PTS-28.500000/TB'];
        yield 'audio from an earlier entry point' => [11, 8000, ['-ss', '60.000000'], ['-ss', '30.000000'], 1, 'trim=start=3.750000,setpts=PTS-3.750000/TB', 'atrim=start=26.500000,asetpts=PTS-26.500000/TB'];
        yield 'in a chapter the entry points do not cover' => [100, 0, [], [], 3, 'trim=start=0.000000', 'atrim=start=0.000000'];
    }

    /**
     * Chapter 2 starts at 250 s and chapter 3 at 600 s; a segment lasts 6 s.
     *
     * @param list<string> $videoSeek
     * @param list<string> $audioSeek
     */
    #[DataProvider('dvdEntryPoints')]
    public function testADvdSeekEntersAtTheEntryPointBeforeTheStart(
        int $segment,
        int $audioOffsetMs,
        array $videoSeek,
        array $audioSeek,
        int $chapter,
        string $videoLead,
        string $audioLead,
    ): void {
        $arguments = $this->encoder()->buildStreamArgs(self::entryPointTitle(), QualityTier::p360(), '', '/output', $segment, audioOffsetMs: $audioOffsetMs);
        $video = [...$videoSeek, ...self::dvdClause(2, $chapter, self::DVD_FOLDER)];
        $audio = [...$audioSeek, ...self::dvdClause(2, $chapter, self::DVD_FOLDER)];

        self::assertSame($video, self::openings($arguments, $video)[0]);
        self::assertSame($audio, self::openings($arguments, $audio)[1]);
        self::assertNotContains('-itsoffset', $arguments);
        self::assertSame([$videoLead], self::values($arguments, '-vf'));
        self::assertStringStartsWith($audioLead . ',aresample=first_pts=0', self::values($arguments, '-af')[0]);
    }

    public function testEntryPointsAreEnteredInOrderAndMustAscend(): void
    {
        $title = self::entryPointTitle();

        self::assertSame([1, null, 0.1], $title->entryAt(0.0));
        self::assertSame([1, 30.0, 31.5], $title->entryAt(61.0));
        self::assertSame([2, null, 250.0], $title->entryAt(250.0));

        foreach ([
            [['search' => 0.0, 'start' => 0.1], ['search' => 0.0, 'start' => 0.2]],
            [['search' => 0.0, 'start' => 0.1], ['search' => 1.0, 'start' => 0.1]],
            [['search' => -1.0, 'start' => 0.1]],
            [['search' => 0.0, 'start' => NAN]],
        ] as $points) {
            try {
                VideoSourceInput::disc(self::DVD_FOLDER, new DiscTitle(DiscFormat::Dvd, 2), [], $points);
                self::fail('Entry points out of order were accepted.');
            } catch (InvalidArgumentException) {
            }
        }
    }

    public function testAStreamCopyRefusesADvdTitle(): void
    {
        $this->expectExceptionObject(new InvalidArgumentException('A DVD title is always encoded, never copied.'));
        new CopySegmentArguments()->build(
            VideoSourceInput::disc(self::DVD_FOLDER, new DiscTitle(DiscFormat::Dvd, 1)),
            new PresentationSelection('copy', 'source-hash', 0, 1, 'mp4'),
            '/output',
        );
    }

    /**
     * Past the entry point at 31.5 s, a DVD seek to 60 s draws the subtitle before the lead filters
     * drop the 28.5 s that precede the start, so the stream and the video move together.
     *
     * A Blu-ray title entered at an entry point keeps its clock through the overlay, so the stream and
     * the video share the input offset, and the trim after the overlay drops the lead of both.
     *
     * @return iterable<string, array{0: VideoSourceInput, 1: int, 2: SubtitleBurnIn, 3: string, 4?: float}>
     */
    public static function discBurnIns(): iterable
    {
        $lead = 'trim=start=28.500000,setpts=PTS-28.500000/TB,scale=640:360';
        yield 'DVD past an entry point' => [
            self::entryPointTitle(), 10, new SubtitleBurnIn(self::DVD_FOLDER, true, 4),
            '[0:V:0][0:4]overlay=eof_action=pass:shortest=0,' . $lead . '[burned]',
        ];
        yield 'DVD with subtitles shown later' => [
            self::entryPointTitle(), 10, new SubtitleBurnIn(self::DVD_FOLDER, true, 4, offsetMs: 1500),
            '[0:4]setpts=PTS+1.500000/TB[subtitle];[0:V:0][subtitle]overlay=eof_action=pass:shortest=0,' . $lead . '[burned]',
        ];
        yield 'Blu-ray after a seek with subtitles shown earlier' => [
            VideoSourceInput::disc(self::BLURAY_ROOT, new DiscTitle(DiscFormat::Bluray, 800)), 12, new SubtitleBurnIn(self::BLURAY_ROOT, true, 5, offsetMs: -250),
            '[0:5]setpts=PTS-0.250000/TB[subtitle];[0:V:0][subtitle]overlay=eof_action=pass:shortest=0,scale=640:360[burned]',
        ];
        yield 'Blu-ray entered at an entry point' => [
            self::blurayEntryPointTitle(), 10, new SubtitleBurnIn(self::BLURAY_ROOT, true, 5),
            '[0:V:0][0:5]overlay=eof_action=pass:shortest=0,trim=start=0,scale=640:360[burned]', 600.0,
        ];
    }

    #[DataProvider('discBurnIns')]
    public function testADiscTitleBurnsInAStreamOfTheTitleItsVideoInputOpens(
        VideoSourceInput $source,
        int $segment,
        SubtitleBurnIn $burnIn,
        string $graph,
        ?float $startTime = null,
    ): void {
        $build = fn(?SubtitleBurnIn $subtitle): array => $this->encoder()->buildStreamArgs(
            $source, QualityTier::p360(), 'scale=640:360', '/output', $segment, sourceFrameRate: 29.97, subtitleBurnIn: $subtitle,
            sourceStartTime: $startTime,
        );
        $arguments = $build($burnIn);
        $plain = $build(null);
        $inputs = static fn(array $command): array => array_slice($command, 0, array_search('-map', $command, true));

        self::assertSame($inputs($plain), $inputs($arguments), 'The subtitle opens no input of its own.');
        self::assertSame([$graph], self::values($arguments, '-filter_complex'));
        self::assertSame(['[burned]', '1:a:0'], self::values($arguments, '-map'));
        self::assertNotContains('-vf', $arguments);
    }

    public function testADiscTitleBurnsInNoTextSubtitle(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->encoder()->buildStreamArgs(
            VideoSourceInput::disc(self::DVD_FOLDER, new DiscTitle(DiscFormat::Dvd, 1)),
            QualityTier::p720(),
            '',
            '/output',
            subtitleBurnIn: new SubtitleBurnIn('/cache/subtitles/s5.vtt'),
        );
    }

    public function testTheSubtitleADiscTitleBurnsInIsPartOfItsPresentationIdentity(): void
    {
        $derive = fn(string $path, ?SubtitleBurnIn $burnIn = null, ?string $key = null): PresentationSelection => EncodePresentationIdentity::derive(
            VideoSourceInput::disc($path, new DiscTitle(DiscFormat::Dvd, 1)),
            str_repeat('d', 64),
            $this->probe(),
            QualityTier::p720(),
            AudioProfile::streamingStereo(),
            ['en'],
            $this->encoder(),
            subtitleBurnIn: $burnIn,
            selectedSubtitleKey: $key,
            subtitleRevision: $key === null ? null : 'revision-' . $key,
        );
        $spanish = $derive(self::DVD_FOLDER, new SubtitleBurnIn(self::DVD_FOLDER, true, 4), 's4');

        self::assertSame($spanish->canonicalKey(), $derive('/elsewhere/VIDEO_TS', new SubtitleBurnIn('/elsewhere/VIDEO_TS', true, 4), 's4')->canonicalKey());
        self::assertSame(['s4', 'revision-s4'], [$spanish->selectedSubtitleKey, $spanish->subtitleRevision]);
        foreach ([
            $derive(self::DVD_FOLDER),
            $derive(self::DVD_FOLDER, new SubtitleBurnIn(self::DVD_FOLDER, true, 3), 's3'),
            $derive(self::DVD_FOLDER, new SubtitleBurnIn(self::DVD_FOLDER, true, 4, offsetMs: 500), 's4'),
        ] as $other) {
            self::assertNotSame($spanish->encodingFingerprint, $other->encodingFingerprint);
        }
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

    /** @return iterable<string, array{string, string, ?string}> */
    public static function encoders(): iterable
    {
        yield 'libx265' => ['libx265', 'scale=640:360:flags=fast_bilinear', null];
        yield 'libx264' => ['libx264', 'scale=640:360:flags=fast_bilinear', null];
        yield 'NVENC' => ['h264_nvenc', 'scale_cuda=640:360', null];
        yield 'VAAPI' => ['h264_vaapi', 'scale_vaapi=640:360', 'setsar=r=sar:max=10000'];
        yield 'QSV' => ['h264_qsv', 'scale_qsv=640:360', null];
    }

    /**
     * An anamorphic DVD title keeps its display aspect ratio through its signalled sample aspect
     * ratio: each scaler sets the output SAR from the input SAR and the size change, so nothing in
     * the chain may override it or square the pixels. scale_vaapi sets that ratio on its output link
     * only, so the VAAPI chain stamps each frame with the link's ratio after it.
     */
    #[DataProvider('encoders')]
    public function testAnAnamorphicTitleKeepsItsSampleAspectThroughTheEncode(string $encoder, string $scale, ?string $linkRatio): void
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

        self::assertSame([$scale, ...array_filter([$linkRatio])], array_slice($chain, $linkRatio === null ? -1 : -2), 'The scaler is given the tier size and derives the output SAR itself.');
        // The re-stamp is the only match: the chain's own filter and the -vf argument that carries the chain.
        self::assertSame($linkRatio === null ? [] : [$linkRatio, $filters], array_values($overrides));
    }

    /** Seventeen chapters: the first fifteen 200 s apart, then two that do not fall on a segment boundary. */
    private static function chapteredTitle(): VideoSourceInput
    {
        $starts = array_map(static fn(int $index): float => $index * 200.0, range(0, 14));

        return VideoSourceInput::disc(self::DVD_IMAGE, new DiscTitle(DiscFormat::Dvd, 1), [...$starts, 3650.15, 3820.5]);
    }

    private static function entryPointTitle(): VideoSourceInput
    {
        return VideoSourceInput::disc(self::DVD_FOLDER, new DiscTitle(DiscFormat::Dvd, 2), [0.0, 250.0, 600.0], self::ENTRY_POINTS);
    }

    private static function blurayEntryPointTitle(): VideoSourceInput
    {
        return VideoSourceInput::disc(self::BLURAY_ROOT, new DiscTitle(DiscFormat::Bluray, 800), [], self::BLURAY_ENTRY_POINTS, 1.006933);
    }

    /** @return list<string> */
    private static function dvdClause(int $title, int $chapter, string $path): array
    {
        return ['-format_whitelist', 'dvdvideo,mpeg', '-protocol_whitelist', 'file', '-f', 'dvdvideo', '-title', (string) $title,
            ...($chapter > 1 ? ['-chapter_start', (string) $chapter] : []), '-i', $path];
    }

    /**
     * Each `-i` with its path and the arguments before it, as many as the expected clause holds.
     *
     * @param list<string> $arguments
     * @param list<string> $clause
     * @return list<list<string>>
     */
    private static function openings(array $arguments, array $clause): array
    {
        $length = count($clause);

        return array_map(
            static fn(int $index): array => array_slice($arguments, $index - $length + 2, $length),
            array_keys($arguments, '-i', true),
        );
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
