<?php

declare(strict_types=1);

namespace App\Shared\Domain\ValueObject;

/** What a file with pages is: by its first bytes, or as its name says. */
enum DocumentFormat
{
    case Pdf;
    /** A ZIP, RAR, 7-Zip or TAR archive, as comics are. */
    case Archive;

    /** Readers accept a PDF whose signature stands anywhere in its first 1,024 bytes. */
    public const int HEAD_BYTES = 1024;

    private const array ARCHIVES = ["PK\x03\x04", "Rar!\x1A\x07", "7z\xBC\xAF\x27\x1C"];

    private const int TAR_SIGNATURE_AT = 257;

    /** @param string $head the first HEAD_BYTES of the file */
    public static function ofHead(string $head): ?self
    {
        return match (true) {
            array_any(self::ARCHIVES, static fn (string $signature): bool => str_starts_with($head, $signature)),
            substr($head, self::TAR_SIGNATURE_AT, 5) === 'ustar' => self::Archive,
            str_contains($head, '%PDF-') => self::Pdf,
            default => null,
        };
    }

    /** Any kind of archive may stand behind any of the four extensions: many `.cbr` files are ZIP archives. */
    public static function ofExtension(string $extension): ?self
    {
        return match (strtolower($extension)) {
            'pdf' => self::Pdf,
            'cbz', 'cbr', 'cb7', 'cbt' => self::Archive,
            default => null,
        };
    }
}
