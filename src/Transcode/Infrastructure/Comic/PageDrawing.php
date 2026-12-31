<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\Comic;

use App\Transcode\Application\Port\Document\PageSize;
use App\Transcode\Infrastructure\Document\ConfinedProgram;
use App\Transcode\Infrastructure\FFmpeg\FFmpegArguments;

/** Draws a picture out of a document, the page of a comic or the cover of a book, as a JPEG with FFmpeg under the rules for documents. */
final class PageDrawing
{
    /**
     * What FFmpeg may need for a page. The launcher allows it 512 MiB, and a page that needs 498 on one machine
     * went past that on another.
     */
    private const int DRAWING_BYTES = 440 * 1024 ** 2;

    /** What it needs before the first pixel. This and the bytes for each pixel are measured, with pictures of 8 to 40 million. */
    private const int PROGRAM_BYTES = 65 * 1024 ** 2;

    /** GD decodes a cover in the caller's heap at four bytes a pixel, beside what the import holds. */
    public const int COVER_PIXELS = 8_000_000;

    private const int MAX_SIDE = 65_500;

    /** Null for a file that is no whole picture. */
    public static function measure(string $file, PageFormat $format, string $scratch, int $seconds): ?PageImage
    {
        if ($format !== PageFormat::JpegXl) {
            return PageImage::of($file, $format);
        }
        // PHP knows no JPEG XL.
        $result = ConfinedProgram::run($file, $scratch, [
            'ffprobe', '-v', 'error', '-select_streams', 'v:0', '-show_entries', 'stream=width,height', '-of', 'csv=p=0',
            ...FFmpegArguments::comicPageClause($file, $format->demuxer()),
        ], $seconds, asDocument: true);

        return ConfinedProgram::outcome($result) === null && preg_match('/^([1-9]\d*),([1-9]\d*)$/m', $result['output'], $sides) === 1
            ? new PageImage($format, new PageSize((float) $sides[1], (float) $sides[2]))
            : null;
    }

    /**
     * @param string                $picture  where the JPEG goes; nothing is left there when it cannot be drawn
     * @param int                   $pixels   the largest that the picture may be, whatever its width is
     * @param null|callable(): bool $continue
     */
    public static function draw(string $file, string $picture, int $width, int $pixels, string $scratch, int $seconds, ?callable $continue = null): bool
    {
        $format = PageFormat::of($file);
        $image = $format === null || ($format === PageFormat::Tiff && PageImage::isUndrawableTiff($file)) ? null : self::measure($file, $format, $scratch, $seconds);
        if ($image === null) {
            return false;
        }
        [$ownWidth, $ownHeight] = [$image->size->width, $image->size->height];
        $scale = min(1.0, $width / $ownWidth, self::MAX_SIDE / $ownHeight, sqrt(min($pixels, self::affordablePixels($image)) / ($ownWidth * $ownHeight)));
        [$across, $down] = array_map(static fn(float $side): int => max(1, (int) round($side * $scale)), [$ownWidth, $ownHeight]);
        $scaled = ($image->turn === null ? '' : $image->turn . ',') . "scale={$across}:{$down}:flags=area";
        $result = ConfinedProgram::run($file, $scratch, [
            'ffmpeg', '-nostdin', '-nostats', '-v', 'error', '-filter_threads', '1', '-filter_complex_threads', '1', '-threads', '1',
            '-noautorotate', ...FFmpegArguments::comicPageClause($file, $image->format->demuxer()), '-frames:v', '1',
            '-filter_complex', $image->format->isOpaque()
                ? "[0:v]{$scaled},format=yuvj420p"
                // The page lies on white; without it every transparent place would be black.
                : "color=white:s={$across}x{$down}:r=1:d=1,format=gbrp[paper];[0:v]{$scaled},format=gbrap[page];[paper][page]overlay=format=gbrp:shortest=1,format=yuvj420p",
            '-threads', '1', '-q:v', '3', '-f', 'image2', '-update', '1', $picture,
        ], $seconds, $continue, asDocument: true);
        $isDrawn = ConfinedProgram::outcome($result) === null && $result['code'] === 0
            && array_slice((array) @getimagesize($picture), 0, 3) === [$across, $down, IMAGETYPE_JPEG];
        if (!$isDrawn) {
            @unlink($picture);
        }

        return $isDrawn;
    }

    /** How large a picture FFmpeg can draw beside the decoded page, and a turned copy of that. */
    private static function affordablePixels(PageImage $image): float
    {
        [$decoded, $drawn] = $image->format->isOpaque() ? [3, 10] : [4, 20];
        $source = $image->size->width * $image->size->height * $decoded * ($image->turn === null ? 1 : 2);

        return max(1_000_000, (self::DRAWING_BYTES - self::PROGRAM_BYTES - $source) / $drawn);
    }
}
