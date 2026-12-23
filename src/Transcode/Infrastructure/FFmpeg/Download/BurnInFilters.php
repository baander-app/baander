<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\FFmpeg\Download;

use App\Transcode\Infrastructure\FFmpeg\FFmpegArguments;
use App\Transcode\Infrastructure\FFmpeg\FFmpegInputKind;
use App\Transcode\Infrastructure\FFmpeg\SegmentEncoder;
use App\Transcode\Infrastructure\FFmpeg\SourceInputClauses;

/**
 * The filters that draw a subtitle into a chunk's picture in the encoder's software format, once the
 * picture has its frame, its colours and square pixels, and before it is uploaded.
 */
final class BurnInFilters
{
    /**
     * Draws an ASS script on frames that count from the chunk's start, whose times it moves to the
     * script's clock and back by whole ticks, so that they come out as they were.
     *
     * @param float $start where the chunk starts, in seconds from the source's start
     */
    public static function script(DownloadBurnIn $burnIn, DownloadVideo $video, float $start): string
    {
        $options = ['filename=' . SegmentEncoder::filterPath($burnIn->path)];
        if ($burnIn->fontsDirectory !== null) {
            $options[] = 'fontsdir=' . SegmentEncoder::filterPath($burnIn->fontsDirectory);
        }
        if ($video->tier === null && !$video->picture->squarePixels()) {
            // libass widens its glyphs by the shape the frame shows at.
            [$width, $height] = $video->picture->turned($video->probe->width, $video->probe->height);
            $options[] = sprintf('original_size=%dx%d', (int) round($video->picture->displayWidth($width)), $height);
        }

        return sprintf('setpts=PTS+trunc(%1$.6f/TB),subtitles=%2$s,setpts=PTS-trunc(%1$.6f/TB)', $burnIn->clock + $start, implode(':', $options));
    }

    /**
     * Opens an image stream on a chunk's timeline. It is read from its beginning, because a cue the
     * chunk starts in lies before it.
     *
     * @param array{int, int} $canvas
     * @return list<string>
     */
    public static function imageInput(DownloadBurnIn $burnIn, array $canvas, float $start): array
    {
        return [
            // Without it FFmpeg moves the stream's first cue to zero.
            '-seek_timestamp', '1',
            '-itsoffset', sprintf('%.6f', -($burnIn->clock + $start)),
            '-canvas_size', sprintf('%dx%d', ...$canvas),
            ...FFmpegArguments::inputClause($burnIn->path, FFmpegInputKind::DownloadSubtitleImages),
        ];
    }

    /**
     * Draws the image stream of the command's second input on the picture its filters make, and names
     * the result `[burned]`. The filter graph gives both inputs of `overlay` one colour space, so both
     * carry the picture's own tags: otherwise it converts the picture to the subtitle's, and tags the
     * chunks apart, which then do not join.
     *
     * @param array{int, int} $canvas
     * @param list<string> $picture the filters that end in the encoder's software format, on the chunk's timeline
     * @param list<string> $output the filters after the drawing
     */
    public static function imageGraph(DownloadBurnIn $burnIn, array $canvas, DownloadVideo $video, array $picture, array $output): string
    {
        [$width, $height, $left, $top] = $burnIn->placement($canvas, $video);
        $tenBit = $video->bitDepth === 10;
        $tags = vsprintf('setparams=range=%s:color_primaries=%s:color_trc=%s:colorspace=%s', $burnIn->picture);
        $range = $burnIn->picture['range'] === 'pc' ? 'pc' : 'tv';
        $subtitle = $video->hdr
            ? [
                sprintf('scale=%d:%d', $width, $height),
                'format=gbrap',
                'setparams=color_primaries=bt709:color_trc=bt709:colorspace=gbr:range=pc',
                // The BT.2408 reference white the script's colours are mapped to as well. With more than
                // one slice thread FFmpeg 8.1's zscale leaves lines of a picture with alpha undrawn.
                sprintf('zscale=transfer=%s:primaries=bt2020:matrix=bt2020nc:range=%s:npl=203:threads=1', $video->hlg() ? 'arib-std-b67' : 'smpte2084', $range),
            ]
            : [sprintf('scale=%d:%d:out_color_matrix=%s:out_range=%s', $width, $height, self::matrix($burnIn->picture['matrix'], $video->probe->height), $range)];

        return sprintf(
            '[0:V:0]%s[picture];[1:s:0]%s[subtitle];[picture][subtitle]%s[burned]',
            SourceInputClauses::chain([...$picture, $tags]),
            SourceInputClauses::chain([...$subtitle, $tenBit ? 'format=yuva420p10le' : 'format=yuva420p', $tags]),
            SourceInputClauses::chain([
                sprintf('overlay=x=%d:y=%d:eof_action=pass:shortest=0:format=%s', $left, $top, $tenBit ? 'yuv420p10' : 'yuv420'),
                ...$output,
            ]),
        );
    }

    /** The matrix an SDR picture is shown with, by `scale`'s name: players take an untagged one for BT.601 below HD. */
    private static function matrix(string $tag, int $height): string
    {
        return in_array($tag, ['smpte170m', 'bt470bg'], true) || ($tag === 'unknown' && $height < 720) ? 'smpte170m' : 'bt709';
    }
}
