<?php

declare(strict_types=1);

namespace App\Tests\Fixtures\Comic;

use GdImage;
use ZipArchive;

/** Writes small comics. No image has a program that writes RAR archives, so both kinds are put together here, uncompressed. */
final class SampleComic
{
    /** @param array<string, string> $files contents by name */
    public static function zip(string $path, array $files, ?string $password = null): void
    {
        $archive = new ZipArchive();
        $archive->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        foreach ($files as $name => $contents) {
            $archive->addFromString($name, $contents);
            if ($password !== null) {
                $archive->setEncryptionName($name, ZipArchive::EM_AES_256, $password);
            }
        }
        $archive->close();
    }

    /** @param array<string, string> $files */
    public static function rar4(array $files): string
    {
        $block = static function (int $type, int $flags, string $fields): string {
            $header = pack('Cvv', $type, $flags, 7 + strlen($fields)) . $fields;

            return pack('v', crc32($header) & 0xFFFF) . $header;
        };
        $archive = "Rar!\x1A\x07\x00" . $block(0x73, 0, str_repeat("\0", 6));
        foreach ($files as $name => $contents) {
            $size = strlen($contents);
            // Written under Unix, by version 2.0, stored; then the length of the name and the mode of the file.
            $fields = pack('VVCVVCCvV', $size, $size, 3, crc32($contents), 0x5D000000, 20, 0x30, strlen($name), 0100644) . $name;
            $archive .= $block(0x74, 0x8000, $fields) . $contents;
        }

        return $archive . $block(0x7B, 0x4000, '');
    }

    /** @param array<string, string> $files */
    public static function rar5(array $files): string
    {
        $number = static function (int $value): string {
            for ($bytes = ''; $value > 0x7F; $value >>= 7) {
                $bytes .= chr($value & 0x7F | 0x80);
            }

            return $bytes . chr($value);
        };
        $block = static function (string $fields) use ($number): string {
            $header = $number(strlen($fields)) . $fields;

            return pack('V', crc32($header)) . $header;
        };
        $archive = "Rar!\x1A\x07\x01\x00" . $block($number(1) . $number(0) . $number(0));
        foreach ($files as $name => $contents) {
            $size = $number(strlen($contents));
            // A file with a data area and a checksum, stored, written under Unix.
            $archive .= $block(
                $number(2) . $number(2) . $size . $number(4) . $size . $number(0100644) . pack('V', crc32($contents))
                . $number(0) . $number(1) . $number(strlen($name)) . $name,
            ) . $contents;
        }

        return $archive . $block($number(5) . $number(0) . $number(0));
    }

    /**
     * A page of one colour, in the format of the extension.
     *
     * @param 'jpg'|'png'|'gif'|'webp'|'bmp' $format
     */
    public static function page(string $format, int $width, int $height, int $red, int $green, int $blue): string
    {
        $page = imagecreatetruecolor($width, $height);
        imagefill($page, 0, 0, (int) imagecolorallocate($page, $red, $green, $blue));

        return self::encoded($page, $format);
    }

    /** The same page with an EXIF orientation, as a photo of a page has it. */
    public static function turned(string $jpeg, int $orientation): string
    {
        // One directory of a little-endian TIFF header, with tag 0x0112 as its only entry.
        $exif = "Exif\0\0II*\0" . pack('Vv', 8, 1) . pack('vvVvv', 0x0112, 3, 1, $orientation, 0) . pack('V', 0);

        return substr_replace($jpeg, "\xFF\xE1" . pack('n', strlen($exif) + 2) . $exif, 2, 0);
    }

    /** A page that is transparent except for a square in its middle. */
    public static function transparentPage(int $width, int $height): string
    {
        $page = imagecreatetruecolor($width, $height);
        imagealphablending($page, false);
        imagesavealpha($page, true);
        imagefill($page, 0, 0, (int) imagecolorallocatealpha($page, 0, 0, 0, 127));
        imagefilledrectangle($page, intdiv($width, 4), intdiv($height, 4), intdiv($width * 3, 4), intdiv($height * 3, 4), (int) imagecolorallocate($page, 200, 0, 0));

        return self::encoded($page, 'png');
    }

    /** @param 'jpg'|'png'|'gif'|'webp'|'bmp' $format */
    private static function encoded(GdImage $page, string $format): string
    {
        ob_start();
        match ($format) {
            'jpg' => imagejpeg($page, quality: 90),
            'png' => imagepng($page),
            'gif' => imagegif($page),
            'webp' => imagewebp($page, quality: 90),
            'bmp' => imagebmp($page),
        };

        return (string) ob_get_clean();
    }
}
