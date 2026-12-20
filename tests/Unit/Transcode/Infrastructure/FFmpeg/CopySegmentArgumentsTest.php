<?php

declare(strict_types=1);

namespace Tests\Unit\Transcode\Infrastructure\FFmpeg;

use App\Shared\Domain\ValueObject\DiscFormat;
use App\Shared\Domain\ValueObject\DiscTitle;
use App\Transcode\Domain\ValueObject\AacImplementation;
use App\Transcode\Domain\ValueObject\AudioProfile;
use App\Transcode\Domain\ValueObject\PresentationSelection;
use App\Transcode\Domain\ValueObject\VideoProbeResult;
use App\Transcode\Infrastructure\FFmpeg\CopyAudioConversion;
use App\Transcode\Infrastructure\FFmpeg\CopySegmentArguments;
use App\Transcode\Infrastructure\FFmpeg\VideoSourceInput;
use App\Transcode\Infrastructure\Swoole\TranscodeSessionSubscriber;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CopySegmentArgumentsTest extends TestCase
{
    public function testCopiesAbsoluteStreamsAndNormalizesToActualSourceBoundary(): void
    {
        $builder = new CopySegmentArguments();
        $selection = new PresentationSelection('copy', 'source-hash', 7, 2, 'mp4');
        $args = $builder->build(VideoSourceInput::file('/source.mkv'), $selection, '/output', 6.17);

        self::assertSame(['0:7', '0:2'], $this->values($args, '-map'));
        self::assertSame(['copy'], $this->values($args, '-c'));
        self::assertSame(['6.170000'], $this->values($args, '-ss'));
        self::assertSame(['-6.170000'], $this->values($args, '-output_ts_offset'));
        $input = array_search('-i', $args, true);
        self::assertIsInt($input);
        self::assertLessThan($input, array_search('-ss', $args, true), 'The boundary seek is an input option');
        self::assertGreaterThan($input, array_search('-output_ts_offset', $args, true), 'The boundary offset is an output option so the read burst starts at the boundary');
        foreach (['-vf', '-af', '-b:v', '-b:a', '-force_key_frames', '-shortest', '-r', '-itsoffset'] as $option) {
            self::assertNotContains($option, $args);
        }
        self::assertSame('/output/manifest.mpd', array_last($args));
    }

    public function testReadsTheSourceInOneBurstAndThenAtABoundedRateSoTheLeadThrottleGoverns(): void
    {
        $builder = new CopySegmentArguments();
        $selection = new PresentationSelection('copy', 'source-hash', 0, 1, 'mp4');
        $args = $builder->build(VideoSourceInput::file('/source.mkv'), $selection, '/output');

        self::assertSame(['48'], $this->values($args, '-readrate_initial_burst'));
        self::assertSame(['2.0'], $this->values($args, '-readrate'));
        $input = array_search('-i', $args, true);
        self::assertIsInt($input);
        self::assertLessThan($input, array_search('-readrate_initial_burst', $args, true), 'The burst is an input option');
        self::assertLessThan($input, array_search('-readrate', $args, true), 'The read rate is an input option');
        self::assertLessThan(TranscodeSessionSubscriber::PAUSE_LEAD_SECONDS, CopySegmentArguments::INITIAL_BURST_SECONDS, 'The burst stays under the lead throttle pause mark');
        self::assertGreaterThan(TranscodeSessionSubscriber::RESUME_LEAD_SECONDS, CopySegmentArguments::INITIAL_BURST_SECONDS, 'The burst reaches past the throttle resume mark so the first window is usable at once');
        self::assertGreaterThan(1.0, CopySegmentArguments::READ_RATE, 'The lead regrows after the throttle resumes');
    }

    public function testVideoWithoutAudioMapsOnlySelectedVideo(): void
    {
        $builder = new CopySegmentArguments();
        $selection = new PresentationSelection('copy', 'source-hash', 3, null, 'mp4');
        $args = $builder->build(VideoSourceInput::file('/source.mkv'), $selection, '/output', 3.25);

        self::assertSame(['0:3'], $this->values($args, '-map'));
        self::assertSame(['id=0,streams=v'], $this->values($args, '-adaptation_sets'));
        self::assertSame(['avc1'], $this->values($args, '-tag:v'));
        self::assertSame([], $this->values($args, '-tag:a'));
    }

    public function testTheSourceOpensOnlyAsALibraryVideoContainerWithThePinnedOptionOrder(): void
    {
        $args = new CopySegmentArguments()->build(
            VideoSourceInput::file('/library/Holiday Clip (2021).avi'),
            new PresentationSelection('copy', 'source-hash', 0, 1, 'mp4'),
            '/output',
            6.0,
        );

        self::assertSame([
            '/usr/bin/ffmpeg', '-nostdin', '-hide_banner', '-loglevel', 'error', '-y', '-threads', '1', '-copyts',
            '-seek_timestamp', '1', '-ss', '6.000000', '-readrate_initial_burst', '48', '-readrate', '2.0',
            '-format_whitelist', 'mov,matroska,avi,asf', '-protocol_whitelist', 'file', '-i', '/library/Holiday Clip (2021).avi',
            '-map', '0:0', '-map', '0:1', '-c', 'copy', '-tag:v', 'avc1', '-tag:a', 'mp4a', '-sn', '-dn',
            '-f', 'dash', '-seg_duration', '6', '-dash_segment_type', 'mp4', '-format_options', 'movflags=+negative_cts_offsets',
            '-use_template', '1', '-use_timeline', '1', '-hls_playlist', '1', '-hls_master_name', 'master.m3u8',
            '-adaptation_sets', 'id=0,streams=v id=1,streams=a', '-init_seg_name', 'init-$RepresentationID$.mp4',
            '-media_seg_name', 'track-$RepresentationID$-seg-$Number%05d$.m4s', '-output_ts_offset', '-6.000000',
            '/output/manifest.mpd',
        ], $args);
    }

    /**
     * The copy opens the playlist through the confined `bluray:` input, seeks to the keyframe boundary
     * on the title's own clock, which starts past zero, and trims the converted audio at that boundary
     * itself, since an accurate seek would trim it at the boundary plus the clock's start.
     */
    public function testABlurayTitleCopiesItsVideoAndConvertsItsAudioFromTheBoundary(): void
    {
        $args = new CopySegmentArguments()->build(
            VideoSourceInput::disc('/library/Films/Heat (1995)', new DiscTitle(DiscFormat::Bluray, 1)),
            new PresentationSelection('copy', 'source-hash', 0, 1, 'mp4'),
            '/output',
            603.003,
            'h264',
            new CopyAudioConversion(AudioProfile::streamingStereo(), AacImplementation::Bac, 'aformat=channel_layouts=stereo'),
        );

        self::assertSame([
            '/usr/bin/ffmpeg', '-nostdin', '-hide_banner', '-loglevel', 'error', '-y', '-threads', '1', '-copyts',
            '-seek_timestamp', '1', '-ss', '603.003000', '-noaccurate_seek', '-readrate_initial_burst', '48', '-readrate', '2.0',
            '-format_whitelist', 'mpegts', '-protocol_whitelist', 'file,bluray', '-playlist', '1', '-i', 'bluray:/library/Films/Heat (1995)',
            '-map', '0:0', '-map', '0:1', '-c:v', 'copy', '-tag:v', 'avc1',
            '-c:a', 'libbac', '-b:a', '128000', '-ac', '2', '-ar', '48000', '-af', 'atrim=start=603.003000,aformat=channel_layouts=stereo,aresample=48000:first_pts=28944144',
            '-sn', '-dn', '-f', 'dash', '-seg_duration', '6', '-dash_segment_type', 'mp4', '-format_options', 'movflags=+negative_cts_offsets',
            '-use_template', '1', '-use_timeline', '1', '-hls_playlist', '1', '-hls_master_name', 'master.m3u8',
            '-adaptation_sets', 'id=0,streams=v id=1,streams=a', '-init_seg_name', 'init-$RepresentationID$.mp4',
            '-media_seg_name', 'track-$RepresentationID$-seg-$Number%05d$.m4s', '-output_ts_offset', '-603.003000',
            '/output/manifest.mpd',
        ], $args);
    }

    /**
     * A Blu-ray title with entry points is read from the entry point whose keyframe is the boundary,
     * one byte seek that libbluray lands on that keyframe, instead of a time seek over the title.
     */
    public function testABlurayTitleWithEntryPointsCopiesFromTheEntryPointsOffset(): void
    {
        $title = VideoSourceInput::disc('/library/Films/Heat (1995)', new DiscTitle(DiscFormat::Bluray, 1), [], [
            ['offset' => 768, 'start' => 0.0],
            ['offset' => 178007424, 'start' => 53.050311],
        ], 1.006933);
        $args = new CopySegmentArguments()->build(
            $title,
            new PresentationSelection('copy', 'source-hash', 0, 1, 'mp4'),
            '/output',
            653.053,
            'h264',
            new CopyAudioConversion(AudioProfile::streamingStereo(), AacImplementation::Ffmpeg, ''),
            178007424,
        );

        self::assertSame([
            '/usr/bin/ffmpeg', '-nostdin', '-hide_banner', '-loglevel', 'error', '-y', '-threads', '1', '-copyts',
            '-skip_initial_bytes', '178007424', '-readrate_initial_burst', '48', '-readrate', '2.0',
            '-format_whitelist', 'mpegts', '-protocol_whitelist', 'file,bluray', '-playlist', '1', '-i', 'bluray:/library/Films/Heat (1995)',
        ], array_slice($args, 0, array_search('-i', $args, true) + 2));
        self::assertSame(['atrim=start=653.053000,aresample=48000:first_pts=31346544'], $this->values($args, '-af'));
        self::assertSame(['-653.053000'], $this->values($args, '-output_ts_offset'));
        foreach (['-ss', '-seek_timestamp', '-noaccurate_seek'] as $option) {
            self::assertNotContains($option, $args);
        }

        foreach ([
            static fn(): array => new CopySegmentArguments()->build(
                VideoSourceInput::disc('/library/Films/Heat (1995)', new DiscTitle(DiscFormat::Bluray, 1)),
                new PresentationSelection('copy', 'source-hash', 0, null, 'mp4'), '/output', 653.053, sourceOffset: 178007424,
            ),
            static fn(): array => new CopySegmentArguments()->build(
                VideoSourceInput::file('/source.mkv'), new PresentationSelection('copy', 'source-hash', 0, null, 'mp4'), '/output', 6.0, sourceOffset: 0,
            ),
            static fn(): array => new CopySegmentArguments()->build(
                $title, new PresentationSelection('copy', 'source-hash', 0, null, 'mp4'), '/output', 653.053, sourceOffset: -192,
            ),
        ] as $invalid) {
            try {
                $invalid();
                self::fail('A copy read a source from a byte offset it cannot enter at.');
            } catch (InvalidArgumentException) {
            }
        }
    }

    public function testAnHevcCopyNamesTheSampleEntryBrowsersDeclare(): void
    {
        $args = new CopySegmentArguments()->build(
            VideoSourceInput::disc('/library/Films/heat.iso', new DiscTitle(DiscFormat::Bluray, 800)),
            new PresentationSelection('copy', 'source-hash', 0, null, 'mp4'),
            '/output',
            600.0,
            'hevc',
            new CopyAudioConversion(AudioProfile::streamingStereo(), AacImplementation::Ffmpeg, ''),
        );

        self::assertSame(['hvc1'], $this->values($args, '-tag:v'));
        self::assertSame(['copy'], $this->values($args, '-c'), 'Without selected audio nothing is converted');
        foreach (['-noaccurate_seek', '-c:a', '-af'] as $option) {
            self::assertNotContains($option, $args);
        }
    }

    /** @return iterable<string, array{string, string, list<string>}> */
    public static function passedThroughAudio(): iterable
    {
        yield 'TrueHD, which the MP4 muxer marks experimental' => ['truehd', 'mlpa', ['experimental']];
        yield 'E-AC-3' => ['eac3', 'ec-3', []];
        yield 'AC-3' => ['ac3', 'ac-3', []];
        yield 'DTS' => ['dts', 'mp4a', []];
    }

    /**
     * A Blu-ray title's audio kept for a passthrough destination is copied under its MP4 sample entry:
     * the title's MPEG-TS stream type is no MP4 tag, and the DASH muxer refuses it.
     *
     * @param list<string> $strict
     */
    #[DataProvider('passedThroughAudio')]
    public function testABlurayTitleCopiesThePassedThroughAudioUnderItsMp4SampleEntry(string $codec, string $tag, array $strict): void
    {
        $args = new CopySegmentArguments()->build(
            VideoSourceInput::disc('/library/Films/Heat (1995)', new DiscTitle(DiscFormat::Bluray, 1)),
            new PresentationSelection('copy', 'source-hash', 0, 1, 'mp4', audioPassthrough: true),
            '/output',
            603.003,
            'hevc',
            audioCodec: $codec,
        );

        self::assertSame(['0:0', '0:1'], $this->values($args, '-map'));
        self::assertSame([['copy'], ['hvc1'], [$tag], $strict], [
            $this->values($args, '-c'), $this->values($args, '-tag:v'), $this->values($args, '-tag:a'), $this->values($args, '-strict'),
        ]);
        foreach (['-c:a', '-b:a', '-ac', '-af', '-noaccurate_seek'] as $option) {
            self::assertNotContains($option, $args);
        }
        self::assertSame(['id=0,streams=v id=1,streams=a'], $this->values($args, '-adaptation_sets'));
    }

    public function testACopyPassesOnlyAudioAnMp4SampleEntryCarries(): void
    {
        $this->expectExceptionObject(new InvalidArgumentException('A copy passes only AAC, AC-3, E-AC-3, DTS and TrueHD audio.'));

        new CopySegmentArguments()->build(
            VideoSourceInput::disc('/library/Films/Heat (1995)', new DiscTitle(DiscFormat::Bluray, 1)),
            new PresentationSelection('copy', 'source-hash', 0, 1, 'mp4', audioPassthrough: true),
            '/output',
            audioCodec: 'pcm_bluray',
        );
    }

    public function testAVvcCopyNamesTheVvcSampleEntry(): void
    {
        $args = new CopySegmentArguments()->build(
            VideoSourceInput::file('/source.mp4'),
            new PresentationSelection('copy', 'source-hash', 0, null, 'mp4'),
            '/output',
            videoCodec: 'vvc',
        );

        self::assertSame(['vvc1'], $this->values($args, '-tag:v'));
    }

    public function testOnlyH264HevcAndVvcAreCopied(): void
    {
        $this->expectExceptionObject(new InvalidArgumentException('A video copy passes only H.264, HEVC and VVC.'));

        new CopySegmentArguments()->build(VideoSourceInput::file('/source.mkv'), new PresentationSelection('copy', 'source-hash', 0, 1, 'mp4'), '/output', 0.0, 'vc1');
    }

    public function testTheConversionDownmixesSurroundAndKeepsTheSourceLoudness(): void
    {
        $probe = VideoProbeResult::fromProbeOutput(['streams' => [
            ['index' => 0, 'codec_type' => 'video', 'codec_name' => 'h264', 'width' => 1920, 'height' => 1080],
            ['index' => 1, 'codec_type' => 'audio', 'codec_name' => 'truehd', 'channels' => 6, 'channel_layout' => '5.1(side)', 'sample_rate' => '96000'],
        ]])->withSelectedAudioStream(1);

        $conversion = CopyAudioConversion::of($probe, AudioProfile::streamingStereo(), null);

        self::assertSame(AacImplementation::Ffmpeg, $conversion->implementation);
        self::assertStringStartsWith('pan=stereo|', $conversion->filters);
        self::assertStringEndsWith(',aformat=channel_layouts=stereo,aresample=resampler=soxr:osr=48000', $conversion->filters);
        self::assertStringNotContainsString('loudnorm', $conversion->filters);
        $this->expectException(InvalidArgumentException::class);
        CopyAudioConversion::of($probe, AudioProfile::opusStereo(), AacImplementation::Bac);
    }

    /** @param list<string> $arguments
     * @return list<string>
     */
    private function values(array $arguments, string $option): array
    {
        return array_map(static fn(int $index): string => $arguments[$index + 1], array_keys($arguments, $option, true));
    }
}
