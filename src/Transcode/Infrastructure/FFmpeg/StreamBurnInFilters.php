<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\FFmpeg;

use App\Transcode\Domain\ValueObject\QualityTier;
use App\Transcode\Domain\ValueObject\SourceFrame;
use App\Transcode\Domain\ValueObject\SubtitleBurnIn;

/**
 * The options and filters that draw a subtitle into a stream's picture once its filters have given it
 * the tier's frame and SDR colours. That frame keeps the source's display shape, so its pixels are
 * not square when the tier has another shape.
 */
final class StreamBurnInFilters
{
    /** How far before the stream's start an image stream is read, in seconds: a cue on screen at the start began in that time. */
    private const float CUE_LEAD = 30.0;

    /**
     * Opens the source once more for an image stream, on the stream's timeline.
     *
     * @param float $sourceStart the position the stream starts at, in seconds from the source's start
     * @param ?float $sourceTimestampOrigin the verified start of the source's video timestamps, which the
     *                                      command then copies
     * @return list<string>
     */
    public static function imageInput(SubtitleBurnIn $subtitle, float $sourceStart, ?float $sourceTimestampOrigin): array
    {
        $shown = $sourceStart - $subtitle->offsetMs / 1000;
        $from = max(0.0, $shown - self::CUE_LEAD);
        // Without copied timestamps FFmpeg moves the position it seeks to, or the source's start, to zero.
        $clock = $sourceTimestampOrigin === null ? -$from : $sourceTimestampOrigin;

        return [
            ...($sourceTimestampOrigin === null ? [] : ['-seek_timestamp', '1']),
            '-itsoffset', sprintf('%.6f', -($clock + $shown)),
            // An accurate seek drops the cues before the position.
            ...($from > 0.0 ? ['-ss', sprintf('%.6f', ($sourceTimestampOrigin ?? 0.0) + $from), '-noaccurate_seek'] : []),
            ...FFmpegArguments::inputClause($subtitle->path, FFmpegInputKind::LibraryVideo),
        ];
    }

    /**
     * Draws an image stream and names the result `[burned]`. FFmpeg learns a stream's canvas from its
     * first cue, so the canvas is placed frame by frame: a DVD's, or one the size of the source's frame,
     * covers the picture; another one, such as a Blu-ray canvas over a film cropped to its picture, is
     * fitted whole into it at its own shape and centred.
     *
     * The picture is the first input the graph names: FFmpeg before 8.1.4 now and then waits forever on
     * a graph that names a subtitle stream first.
     *
     * @param string $video the video stream's label
     * @param string $image the image stream's label
     * @param float $shift the seconds that move the image stream onto the timeline the filters give the picture
     */
    public static function image(SubtitleBurnIn $subtitle, string $video, string $image, string $videoFilters, QualityTier $tier, ?SourceFrame $source, float $shift): string
    {
        $scale = sprintf('scale=%d:%d', $tier->width, $tier->height);
        if (!$subtitle->coversFrame) {
            $source ??= new SourceFrame($tier->width, $tier->height);
            $pixelWidth = $source->displayWidth() / $source->height * $tier->height / $tier->width;
            $scale = sprintf(
                "scale=w='if(eq(iw,%1\$d)*eq(ih,%2\$d),%3\$d,round(min(%3\$d,iw/ih*%4\$d/%5\$.6f)))':h='if(eq(iw,%1\$d)*eq(ih,%2\$d),%4\$d,round(min(%4\$d,ih/iw*%3\$d*%5\$.6f)))':eval=frame",
                $source->width,
                $source->height,
                $tier->width,
                $tier->height,
                $pixelWidth,
            );
        }

        return sprintf(
            "%s%s[picture];%s%s[subtitle];[picture][subtitle]overlay=x='(W-w)/2':y='(H-h)/2':eof_action=pass:shortest=0[burned]",
            $video,
            $videoFilters === '' ? 'null' : $videoFilters,
            $image,
            SourceInputClauses::chain([$shift === 0.0 ? '' : sprintf('setpts=PTS%+.6f/TB', $shift), $scale]),
        );
    }

    /**
     * Draws a script on frames that count from the stream's start, whose times it moves to the script's
     * clock and back by whole ticks, so that they come out as they were.
     */
    public static function script(SubtitleBurnIn $subtitle, string $videoFilters, ?SourceFrame $source, float $sourceStart): string
    {
        $options = ['filename=' . SegmentEncoder::filterPath($subtitle->path)];
        if ($subtitle->fontsDirectory !== null) {
            $options[] = 'fontsdir=' . SegmentEncoder::filterPath($subtitle->fontsDirectory);
        }
        if ($source !== null) {
            // libass shapes its glyphs by the frame the picture shows at.
            $options[] = sprintf('original_size=%dx%d', (int) round($source->displayWidth()), $source->height);
        }
        $clock = $sourceStart - $subtitle->offsetMs / 1000;

        return SourceInputClauses::chain([
            $videoFilters,
            sprintf('setpts=PTS+trunc(%1$.6f/TB),subtitles=%2$s,setpts=PTS-trunc(%1$.6f/TB)', $clock, implode(':', $options)),
        ]);
    }
}
