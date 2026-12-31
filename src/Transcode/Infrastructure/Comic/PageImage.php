<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\Comic;

use App\Transcode\Application\Port\Document\PageSize;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/** A picture file of a comic, as a reader sees it: a photo that says how it is to be turned is measured turned. */
#[Exclude]
final readonly class PageImage
{
    /** FFmpeg's filter for each orientation that EXIF knows, from 1, which is upright. */
    private const array TURNS = [2 => 'hflip', 'hflip,vflip', 'vflip', 'transpose=0', 'transpose=1', 'transpose=3', 'transpose=2'];

    private const int FIRST_QUARTER_TURN = 5;

    private const int TIFF_COMPRESSION = 259;

    /** FFmpeg draws a TIFF that holds JPEG data as a black page and reports no error. */
    private const array TIFF_AS_JPEG = [6, 7];

    /** @param string|null $turn the filter that sets the picture upright */
    public function __construct(public PageFormat $format, public PageSize $size, public ?string $turn = null)
    {
    }

    /** Null where PHP cannot tell the size; the first part of a file is mostly enough. */
    public static function of(string $file, PageFormat $format): ?self
    {
        if ($format === PageFormat::JpegXl) {
            return null;
        }
        $size = @getimagesize($file);
        if ($size === false || $size[0] < 1 || $size[1] < 1) {
            return null;
        }
        $orientation = $format === PageFormat::Jpeg ? (@exif_read_data($file)['Orientation'] ?? 1) : 1;
        [$width, $height] = is_int($orientation) && $orientation >= self::FIRST_QUARTER_TURN && isset(self::TURNS[$orientation]) ? [$size[1], $size[0]] : $size;

        return new self($format, new PageSize((float) $width, (float) $height), is_int($orientation) ? self::TURNS[$orientation] ?? null : null);
    }

    public static function isUndrawableTiff(string $file): bool
    {
        $handle = @fopen($file, 'rb');
        if ($handle === false) {
            return true;
        }
        try {
            [$short, $long] = fread($handle, 2) === 'II' ? ['v', 'V'] : ['n', 'N'];
            fseek($handle, 4);
            fseek($handle, unpack($long, str_pad((string) fread($handle, 4), 4, "\0"))[1]);
            $count = unpack($short, str_pad((string) fread($handle, 2), 2, "\0"))[1];
            for ($index = 0; $index < $count; ++$index) {
                $field = str_pad((string) fread($handle, 12), 12, "\0");
                if (unpack($short, $field)[1] === self::TIFF_COMPRESSION) {
                    return in_array(unpack($short, $field, 8)[1], self::TIFF_AS_JPEG, true);
                }
            }

            return false;
        } finally {
            fclose($handle);
        }
    }
}
