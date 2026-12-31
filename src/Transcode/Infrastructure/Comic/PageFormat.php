<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\Comic;

/**
 * What a page is by its first bytes. PHP and FFmpeg get only files that begin like one of these: PHP reads a
 * file that it does not know as a single line of text, which takes twice its size of memory.
 */
enum PageFormat
{
    case Jpeg;
    case Png;
    case Gif;
    case Webp;
    case Bmp;
    case Tiff;
    case Avif;
    case JpegXl;

    private const int HEAD_BYTES = 12;

    public static function of(string $file): ?self
    {
        $head = (string) @file_get_contents($file, length: self::HEAD_BYTES);

        return match (true) {
            str_starts_with($head, "\xFF\xD8\xFF") => self::Jpeg,
            str_starts_with($head, "\x89PNG\r\n\x1A\n") => self::Png,
            str_starts_with($head, 'GIF8') => self::Gif,
            str_starts_with($head, 'RIFF') && substr($head, 8) === 'WEBP' => self::Webp,
            str_starts_with($head, 'BM') => self::Bmp,
            str_starts_with($head, "II*\0"), str_starts_with($head, "MM\0*") => self::Tiff,
            substr($head, 4, 4) === 'ftyp' => self::Avif,
            str_starts_with($head, "\xFF\x0A"), $head === "\x00\x00\x00\x0CJXL \x0D\x0A\x87\x0A" => self::JpegXl,
            default => null,
        };
    }

    /** The demuxer of FFmpeg that reads it. */
    public function demuxer(): string
    {
        return match ($this) {
            self::Jpeg => 'jpeg_pipe',
            self::Png => 'png_pipe',
            self::Gif => 'gif',
            self::Webp => 'webp_pipe',
            self::Bmp => 'bmp_pipe',
            self::Tiff => 'tiff_pipe',
            self::Avif => 'mov',
            self::JpegXl => 'jpegxl_pipe',
        };
    }

    public function isOpaque(): bool
    {
        return $this === self::Jpeg || $this === self::Bmp;
    }
}
