<?php

declare(strict_types=1);

namespace App\Tests\Fixtures\Transcode;

use App\Transcode\Domain\ValueObject\QualityTier;
use App\Transcode\Infrastructure\FFmpeg\SegmentEncoder;

/** Streams generated videos that lie on their side or upside down and carry a display matrix, as a phone writes them. */
trait StreamsTurnedSources
{
    use StreamsSources;

    /** The stream shows what FFmpeg's own decoder shows of the source, and no player has to turn it. */
    private function assertStandsUpright(SegmentEncoder $encoder, int $degrees, ?QualityTier $tier): void
    {
        $lying = $this->directory . '/lying.mp4';
        $source = $this->directory . '/source.mp4';
        $this->runMedia(['/usr/bin/ffmpeg', '-nostdin', '-v', 'error', '-f', 'lavfi', '-i', 'testsrc2=s=1280x720:r=25:d=1', '-pix_fmt', 'yuv420p', '-c:v', 'libx264', '-preset', 'veryfast', $lying]);
        $this->runMedia(['/usr/bin/ffmpeg', '-nostdin', '-v', 'error', '-display_rotation', (string) $degrees, '-i', $lying, '-c', 'copy', $source]);
        $probe = $this->videoProbe($source);
        $shown = $degrees === 180 ? [1280, 720] : [720, 1280];
        self::assertSame([$shown, true], [[$probe->width, $probe->height], $probe->isTurned()]);
        $tier ??= QualityTier::source($probe->width, $probe->height);

        $filters = $encoder->forSource(false, $probe->isTurned())->buildVideoFilters($probe, $tier);
        $published = $this->stream($encoder, $source, $tier, $filters, $probe->frame());

        $stream = $this->probe($published, ['-show_streams'])['streams'][0];
        self::assertSame([$tier->width, $tier->height], [$stream['width'], $stream['height']]);
        self::assertSame($degrees === 180 ? '16:9' : '9:16', $stream['display_aspect_ratio']);
        self::assertNull($this->videoProbe($published)->rotation, 'The picture is turned already.');
        $same = sprintf('scale=%d:%d,setsar=1,settb=1/25,setpts=N', $shown[0] / 4, $shown[1] / 4);
        $measured = $this->directory . '/psnr.log';
        $this->runMedia(['/usr/bin/ffmpeg', '-nostdin', '-v', 'error', '-i', $published, '-i', $source,
            '-lavfi', sprintf('[0:v]%1$s[a];[1:v]%1$s[b];[a][b]psnr=stats_file=%2$s', $same, $measured), '-f', 'null', '-']);
        preg_match_all('/ psnr_avg:([0-9.]+|inf) /', (string) file_get_contents($measured), $frames);
        self::assertNotEmpty($frames[1]);
        self::assertGreaterThan(24.0, array_map(floatval(...), $frames[1]) |> min(...));
    }

    /** @return iterable<string, array{int, ?QualityTier}> */
    public static function turns(): iterable
    {
        foreach ([90, 180, 270] as $degrees) {
            yield $degrees . ' degrees at the source frame' => [$degrees, null];
            yield $degrees . ' degrees at 360p' => [$degrees, QualityTier::p360()->framing(...($degrees === 180 ? [1280, 720] : [720, 1280]))];
        }
    }
}
