<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transcode\Infrastructure\Packaging;

use App\Transcode\Application\DTO\MediaTrack;
use App\Transcode\Infrastructure\Packaging\PublishedPresentation;
use App\Transcode\Infrastructure\Packaging\PublishedSegment;
use App\Transcode\Infrastructure\Packaging\PublishedTrack;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PublishedPresentationTest extends TestCase
{
    public function testCopiedAudioStartingShortlyAfterVideoCoversTheStartCursor(): void
    {
        // Video from tick 0 at 16 kHz in twelve 6 s segments; copied AAC begins 0.261 s later.
        $presentation = self::presentation(self::track(MediaTrack::Video, 16000, 0, 96000, 12), self::track(MediaTrack::Audio, 48000, 12528, 288768, 3));

        self::assertTrue($presentation->covers(0.0, true, 3600.0));
        self::assertTrue($presentation->covers(0.0, true));
        self::assertTrue($presentation->covers(0.1, true, 3600.0));
        self::assertTrue($presentation->covers(0.261, true, 3600.0));
        self::assertTrue($presentation->covers((12528 - 0.4) / 48000, true, 3600.0), 'A cursor within half a tick before the first sample stays covered.');
        self::assertFalse($presentation->covers(18.4, true, 3600.0), 'The lead-in applies only before the first sample, never past the published tail.');
    }

    /**
     * A paused copy at 25 s starts one keyframe early, at 16.667 s, so its local cursor
     * 25.0 - 16.667 = 8.332999999999998 lies a float step below the end of video segment 0 at
     * 133 328 ticks. A browser places that seek in whole microseconds, on the segment's end.
     */
    public function testACursorAFloatStepBelowASegmentEndIsCoveredOnlyByTheNextSegment(): void
    {
        $cursor = 25.0 - 16.667;

        self::assertFalse(self::presentation(self::track(MediaTrack::Video, 16000, 0, 133328, 1), self::copiedAudio())->covers($cursor, true, 3600.0));
        self::assertTrue(self::presentation(self::track(MediaTrack::Video, 16000, 0, 133328, 2), self::copiedAudio())->covers($cursor, true, 3600.0));
    }

    public function testACursorInsideASegmentOrOnItsStartIsCoveredByThatSegment(): void
    {
        $first = self::presentation(self::track(MediaTrack::Video, 16000, 0, 133328, 1), self::copiedAudio());
        $both = self::presentation(self::track(MediaTrack::Video, 16000, 0, 133328, 2), self::copiedAudio());

        self::assertTrue($first->covers(8.3, true, 3600.0));
        self::assertFalse($first->covers(8.333, true, 3600.0), 'The start of segment 1 is not covered by segment 0.');
        self::assertTrue($both->covers(8.333, true, 3600.0));
    }

    /** The source's stated duration, 8.35 s, runs past the last segment, so a cursor on that segment's end is not the source's end. */
    public function testOnlyACompletePresentationCoversACursorThatRoundsOntoItsLastSegmentsEnd(): void
    {
        $cursor = 25.0 - 16.667;
        $video = self::track(MediaTrack::Video, 16000, 0, 133328, 1);
        $complete = new PublishedPresentation(true, [], [], [MediaTrack::Video->value => $video]);

        self::assertTrue($complete->covers(8.333, false, 8.333), 'The last tick covers the source end.');
        self::assertTrue($complete->covers($cursor, false, 8.35));
        self::assertFalse(self::presentation($video, null)->covers($cursor, false, 8.35), 'A growing presentation waits for its next segment.');
    }

    public function testStartGapAtOrBeyondTheLeadInStaysUncovered(): void
    {
        $video = self::track(MediaTrack::Video, 16000, 0, 96000, 12);

        self::assertFalse(self::presentation($video, self::track(MediaTrack::Audio, 48000, 28800, 288768, 3))->covers(0.0, true, 3600.0));
        self::assertFalse(self::presentation($video, self::track(MediaTrack::Audio, 48000, 24000, 288768, 3))->covers(0.0, true, 3600.0));
        self::assertFalse(self::presentation(self::track(MediaTrack::Video, 16000, 9600, 96000, 12), null)->covers(0.0, false, 3600.0));
    }

    public function testLeadInDoesNotBridgeAHoleAfterTheFirstSample(): void
    {
        $audio = new PublishedTrack(MediaTrack::Audio, '1', 'mp4a.40.2', 48000, 0, 'init-1.mp4', [
            new PublishedSegment(0, 1, 12528, 288768, 'track-1-seg-00001.m4s'),
            new PublishedSegment(1, 2, 312528, 288768, 'track-1-seg-00002.m4s'),
        ], [], []);
        $presentation = self::presentation(self::track(MediaTrack::Video, 16000, 0, 96000, 12), $audio);

        self::assertTrue($presentation->covers(0.0, true, 3600.0));
        self::assertFalse($presentation->covers(6.4, true, 3600.0), 'A gap between published segments stays uncovered.');
        self::assertTrue($presentation->covers(6.6, true, 3600.0));
    }

    /** @param list<int> $listed */
    #[DataProvider('finishedAudio')]
    public function testAPlaylistLeavesOutTheAudioThatOnlyAnEncodersLeadInPushedPastTheEnd(MediaTrack $kind, int $lastDuration, bool $complete, array $listed): void
    {
        $track = new PublishedTrack($kind, '1', 'mp4a.40.2', 48000, 0, 'init-1.mp4', [
            new PublishedSegment(0, 1, 0, 286720, 'track-1-seg-00001.m4s'),
            new PublishedSegment(1, 2, 286720, $lastDuration, 'track-1-seg-00002.m4s'),
        ], [], []);
        $segments = $track->listedSegments($complete);

        self::assertSame($listed, array_column($segments, 'ordinal'));
    }

    /** @return iterable<string, array{MediaTrack, int, bool, list<int>}> */
    public static function finishedAudio(): iterable
    {
        // 1280 ticks are the 27 ms that 30 seconds of AAC leave after segments of six seconds.
        yield 'the lead-in of a finished track' => [MediaTrack::Audio, 1280, true, [0]];
        yield 'a track that still grows' => [MediaTrack::Audio, 1280, false, [0, 1]];
        yield 'a tenth of a second, which is heard' => [MediaTrack::Audio, 4800, true, [0, 1]];
        yield 'a last frame of video, which is shown' => [MediaTrack::Video, 1280, true, [0, 1]];
    }

    public function testAPlaylistKeepsTheOnlySegmentOfAShortTrack(): void
    {
        $segment = new PublishedSegment(0, 1, 0, 1280, 'track-1-seg-00001.m4s');
        $track = new PublishedTrack(MediaTrack::Audio, '1', 'mp4a.40.2', 48000, 0, 'init-1.mp4', [$segment], [], []);

        self::assertSame([$segment], $track->listedSegments(true));
    }

    /** Copied AAC from tick 768 at 48 kHz, cut at the video's keyframes. */
    private static function copiedAudio(): PublishedTrack
    {
        return new PublishedTrack(MediaTrack::Audio, '1', 'mp4a.40.2', 48000, 0, 'init-1.mp4', [
            new PublishedSegment(0, 1, 768, 288744, 'track-1-seg-00001.m4s'),
            new PublishedSegment(1, 2, 289512, 288768, 'track-1-seg-00002.m4s'),
        ], [], []);
    }

    private static function presentation(PublishedTrack $video, ?PublishedTrack $audio): PublishedPresentation
    {
        return new PublishedPresentation(false, [], [], array_filter(
            [MediaTrack::Video->value => $video, MediaTrack::Audio->value => $audio],
            static fn(?PublishedTrack $track): bool => $track !== null,
        ));
    }

    private static function track(MediaTrack $kind, int $timescale, int $start, int $duration, int $count): PublishedTrack
    {
        $id = $kind === MediaTrack::Video ? 0 : 1;
        $segments = [];
        for ($ordinal = 0; $ordinal < $count; ++$ordinal) {
            $segments[] = new PublishedSegment($ordinal, $ordinal + 1, $start + $ordinal * $duration, $duration, sprintf('track-%d-seg-%05d.m4s', $id, $ordinal + 1));
        }
        return new PublishedTrack($kind, (string) $id, $kind === MediaTrack::Video ? 'avc1.64001f' : 'mp4a.40.2', $timescale, 0, sprintf('init-%d.mp4', $id), $segments, [], []);
    }
}
