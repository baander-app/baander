<?php

declare(strict_types=1);

namespace Tests\Unit\Transcode\Infrastructure\FFmpeg;

use App\Transcode\Domain\ValueObject\PresentationSelection;
use App\Transcode\Infrastructure\FFmpeg\CopySourceTiming;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CopySourceTimingTest extends TestCase
{
    public function testUsesActualVideoOriginAndIrregularPrecedingKeyframe(): void
    {
        $timing = CopySourceTiming::fromProbe([
            'format' => ['start_time' => '3.229', 'duration' => '20.620'],
            'streams' => [
                ['index' => 7, 'codec_type' => 'video', 'codec_name' => 'h264', 'start_time' => '3.250', 'tags' => ['DURATION' => '00:00:20.620']],
                ['index' => 2, 'codec_type' => 'audio', 'codec_name' => 'aac'],
            ],
            'packets' => [['stream_index' => 7, 'pts_time' => '3.250', 'flags' => 'K_']],
        ], new PresentationSelection('copy', 'hash', 7, 2, 'mp4'));
        self::assertSame(3.25, $timing->origin);
        self::assertEqualsWithDelta(17.37, $timing->duration, 0.000001);
        self::assertSame(3.25, $timing->boundary([
            ['pts_time' => '3.250', 'flags' => 'K_'],
            ['pts_time' => '6.170', 'flags' => 'K_'],
            ['pts_time' => '11.450', 'flags' => 'K_'],
        ], 7.0));
    }

    #[DataProvider('boundaryPositions')]
    public function testKeepsOneEarlierGopForAudioPreroll(float $position, float $expected): void
    {
        $timing = CopySourceTiming::fromProbe([
            'format' => ['duration' => '30'],
            'streams' => [
                ['index' => 0, 'codec_type' => 'video', 'codec_name' => 'h264'],
                ['index' => 1, 'codec_type' => 'audio', 'codec_name' => 'aac'],
            ],
            'packets' => [['stream_index' => 0, 'pts_time' => '0', 'flags' => 'K_']],
        ], new PresentationSelection('copy', 'hash', 0, 1, 'mp4'));
        self::assertSame($expected, $timing->boundary([
            ['best_effort_timestamp_time' => '13', 'key_frame' => 1],
            ['best_effort_timestamp_time' => '12', 'key_frame' => 1],
            ['best_effort_timestamp_time' => '0', 'key_frame' => 1],
            ['best_effort_timestamp_time' => '11', 'key_frame' => 1],
        ], $position));
    }

    /** @return iterable<string, array{float, float}> */
    public static function boundaryPositions(): iterable
    {
        yield 'origin' => [0.0, 0.0];
        yield 'before second keyframe' => [10.0, 0.0];
        yield 'exact keyframe' => [12.0, 11.0];
        yield 'one millisecond after' => [12.001, 11.0];
        yield 'five milliseconds after' => [12.005, 11.0];
    }

    /**
     * The audio's start is its earliest probed packet, AAC priming included, or its stream's start when
     * the probe read none of its packets.
     *
     * @param list<array<string, mixed>> $audioPackets
     */
    #[DataProvider('audioStarts')]
    public function testTheAudioStartsAfterABoundaryWhenItsFirstPacketDoes(array $audioPackets, ?string $streamStart, float $boundary, float $delay, bool $after): void
    {
        $timing = CopySourceTiming::fromProbe([
            'format' => ['duration' => '30'],
            'streams' => [
                ['index' => 0, 'codec_type' => 'video', 'codec_name' => 'h264'],
                ['index' => 1, 'codec_type' => 'audio', 'codec_name' => 'aac', ...($streamStart === null ? [] : ['start_time' => $streamStart])],
            ],
            'packets' => [['stream_index' => 0, 'pts_time' => '0', 'flags' => 'K_'], ...$audioPackets],
        ], new PresentationSelection('copy', 'hash', 0, 1, 'mp4'));

        self::assertEqualsWithDelta($delay, $timing->audioDelay($boundary), 0.000001);
        self::assertSame($after, $timing->audioStartsAfter($boundary));
    }

    /** @return iterable<string, array{list<array<string, mixed>>, ?string, float, float, bool}> */
    public static function audioStarts(): iterable
    {
        $packet = static fn(string $time): array => ['stream_index' => 1, 'pts_time' => $time, 'flags' => 'K_'];
        yield 'priming before the keyframe' => [[$packet('-0.021'), $packet('0.000')], '0.000000', 0.0, 0.0, false];
        yield 'audible 15 ms late, its priming still first' => [[$packet('-0.006')], '0.015000', 0.0, 0.0, false];
        yield 'a millisecond of rounding' => [[$packet('0.001')], '0.022000', 0.0, 0.001, false];
        yield 'audible 40 ms late' => [[$packet('0.019')], '0.040000', 0.0, 0.019, true];
        yield 'half a second late' => [[$packet('0.479')], '0.500000', 0.0, 0.479, true];
        yield 'a later boundary past its start' => [[$packet('0.479')], '0.500000', 4.0, 0.0, false];
        yield 'no packet among the probed, by its stream start' => [[], '6.000000', 0.0, 6.0, true];
        yield 'an unknown start' => [[], null, 0.0, 0.0, false];
    }

    public function testAVvcSourceTimesAndCopies(): void
    {
        $timing = CopySourceTiming::fromProbe([
            'format' => ['duration' => '30'],
            'streams' => [['index' => 0, 'codec_type' => 'video', 'codec_name' => 'vvc']],
            'packets' => [['stream_index' => 0, 'pts_time' => '0', 'flags' => 'K_']],
        ], new PresentationSelection('copy', 'hash', 0, null, 'mp4'));

        self::assertSame(['vvc', 0.0], [$timing->videoCodec, $timing->origin]);
    }

    public function testACopyWithoutAudioHasNoAudioToConvert(): void
    {
        $timing = CopySourceTiming::fromProbe([
            'format' => ['duration' => '30'],
            'streams' => [
                ['index' => 0, 'codec_type' => 'video', 'codec_name' => 'h264'],
                ['index' => 1, 'codec_type' => 'audio', 'codec_name' => 'aac', 'start_time' => '6.000000'],
            ],
            'packets' => [['stream_index' => 0, 'pts_time' => '0', 'flags' => 'K_']],
        ], new PresentationSelection('copy', 'hash', 0, null, 'mp4'));

        self::assertNull($timing->audioStart);
        self::assertFalse($timing->audioStartsAfter(0.0));
    }

    public function testOnlyUsesKeyframesPresentInTheVerifiedFrameList(): void
    {
        $timing = CopySourceTiming::fromProbe([
            'format' => ['duration' => '30'],
            'streams' => [['index' => 0, 'codec_type' => 'video', 'codec_name' => 'h264']],
            'packets' => [['stream_index' => 0, 'pts_time' => '0', 'flags' => 'K_']],
        ], new PresentationSelection('copy', 'hash', 0, null, 'mp4'));
        self::assertSame(3.0, $timing->boundary([['pts_time' => '3', 'flags' => 'K_']], 4.0));
        foreach ([[], [['pts_time' => '3', 'flags' => '__']], [['pts_time' => '5', 'flags' => 'K_']]] as $frames) {
            try {
                $timing->boundary($frames, 4.0);
                self::fail('Copy selected a boundary without a verified eligible keyframe.');
            } catch (\RuntimeException $error) {
                self::assertSame('No source keyframe was found for the requested position.', $error->getMessage());
            }
        }
    }

    public function testTheFramecrcListingKeepsKeyPacketPresentationTimesInItsTimeBase(): void
    {
        $listing = <<<'CRC'
            0,       1024,       2048,      512,     4101, 0xc4b57c4e
            #extradata 0:       45, 0x21c80e80
            #software: Lavf62.12.100
            #tb 0: 1/12288
            #media_type 0: video
            #codec_id 0: h264
            0,      38912,      39936,      512,     4101, 0xc4b57c4e
            0,      39424,      41472,      512,     1665, 0xd2c63a26, F=0x0
            0,      88064,      89088,      512,     4646, 0x62ed24e1, S=1,        8, 0x05de00d1
            0,     110592,     112640,      512,     4630, 0x0a1d6b10, F=0x5
            0,     120832,     122880,      512,     4600, 0x0a1d6b11, F=0x4
            1,     133120,     135168,     1024,      371, 0x2c8e3b1a
            0,     garbage
            0,     135168,        N/A,      512,     4600, 0x0a1d6b12

            0,     137216,     138240,      512,     4630, 0x0a1d6b13
            CRC;

        self::assertSame([
            ['key_frame' => 1, 'best_effort_timestamp_time' => 3.25],
            ['key_frame' => 1, 'best_effort_timestamp_time' => 7.25],
            ['key_frame' => 1, 'best_effort_timestamp_time' => 112640 / 12288],
            ['key_frame' => 1, 'best_effort_timestamp_time' => 11.25],
        ], CopySourceTiming::keyframes($listing));
    }

    public function testAKeyPacketWithoutPresentationTimeFallsBackToItsDecodeTime(): void
    {
        $listing = <<<'CRC'
            #tb 0: 1/24
            0,          0, -9223372036854775808,        1,     4137, 0x66288469
            0,          1, -9223372036854775808,        1,      912, 0x1a2b3c4d, F=0x0
            0,        172, -9223372036854775808,        1,     4683, 0x53642dd3
            0, -9223372036854775808, -9223372036854775808,        1,     4683, 0x53642dd4
            CRC;

        self::assertSame([
            ['key_frame' => 1, 'best_effort_timestamp_time' => 0.0],
            ['key_frame' => 1, 'best_effort_timestamp_time' => 172 / 24],
        ], CopySourceTiming::keyframes($listing));
    }

    /**
     * The synthetic HDMV feature as FFmpeg 8.1 probes its playlist: the clock starts at 600 s and the
     * transport stream's bitrate estimate ends the video 0.876 s before the playlist's stated 12.012 s.
     *
     * @return array<string, mixed>
     */
    private static function blurayFeatureProbe(string $videoCodec = 'h264'): array
    {
        return [
            'format' => ['format_name' => 'mpegts', 'start_time' => '600.000000', 'duration' => '11.168000'],
            'streams' => [
                ['index' => 0, 'codec_type' => 'video', 'codec_name' => $videoCodec, 'start_time' => '600.000000', 'duration' => '11.136111'],
                ['index' => 1, 'codec_type' => 'audio', 'codec_name' => 'ac3', 'start_time' => '600.000000', 'duration' => '11.168000'],
            ],
            'packets' => [
                ['stream_index' => 1, 'pts_time' => '600.000000', 'flags' => 'K__'],
                ['stream_index' => 0, 'pts_time' => '600.000000', 'flags' => 'K__'],
            ],
        ];
    }

    public function testABlurayTitleIsTimedByItsPlaylistAndConvertsItsAudio(): void
    {
        $selection = new PresentationSelection('copy', 'hash', 0, 1, 'mp4');

        $timing = CopySourceTiming::fromProbe(self::blurayFeatureProbe('hevc'), $selection, 12.012, true);

        self::assertSame([600.0, 'hevc'], [$timing->origin, $timing->videoCodec]);
        self::assertEqualsWithDelta(12.012, $timing->duration, 0.000001);
        self::assertSame(603.003, $timing->boundary([
            ['key_frame' => 1, 'best_effort_timestamp_time' => 600.0],
            ['key_frame' => 1, 'best_effort_timestamp_time' => 603.003],
            ['key_frame' => 1, 'best_effort_timestamp_time' => 604.004],
            ['key_frame' => 1, 'best_effort_timestamp_time' => 605.005],
        ], 4.5), 'A seek keeps one GOP before the cursor on the title clock');
        $this->expectExceptionObject(new \RuntimeException('The selected source streams no longer support copy delivery.'));
        CopySourceTiming::fromProbe(self::blurayFeatureProbe(), $selection, 12.012);
    }

    /** A 6 s segment ends at the next keyframe, so the target duration covers the largest keyframe gap. */
    public function testTheTargetDurationFromAStatedKeyframeGapMatchesTheListing(): void
    {
        $timing = CopySourceTiming::fromProbe(self::blurayFeatureProbe('hevc'), new PresentationSelection('copy', 'hash', 0, 1, 'mp4'), 12.012, true);
        $listing = array_map(static fn(int $second): array => ['key_frame' => 1, 'best_effort_timestamp_time' => 600.0 + $second * 1.001], range(0, 11));

        self::assertSame(8.0, $timing->targetDuration($listing));
        self::assertSame(8.0, $timing->targetDurationForGap(1.006933), 'The EP map widens the gap by its precision');
        self::assertSame(9.0, $timing->targetDurationForGap(2.008178));
        self::assertSame(13.0, $timing->targetDurationForGap(30.0), 'The title lasts 12.012 s');
    }

    public function testAListingWithoutATimeBaseHasNoKeyframes(): void
    {
        self::assertSame([], CopySourceTiming::keyframes("0,       3167,       3250,       41,     4101, 0xc4b57c4e\n"));
        self::assertSame([], CopySourceTiming::keyframes("#tb 0: 1/0\n0,       3167,       3250,       41,     4101, 0xc4b57c4e\n"));
    }
}
