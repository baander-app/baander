<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transcode\Infrastructure\Packaging;

use App\Transcode\Application\DTO\MediaTrack;
use App\Transcode\Infrastructure\Packaging\PublishedPresentation;
use App\Transcode\Infrastructure\Packaging\PublishedSegment;
use App\Transcode\Infrastructure\Packaging\PublishedTrack;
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
        self::assertFalse($presentation->covers(18.4, true, 3600.0), 'The lead-in applies only before the first sample, never past the published tail.');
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
