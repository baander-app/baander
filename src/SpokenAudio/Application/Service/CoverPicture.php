<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\Service;

/** A picture that can be a cover: a JPEG, PNG or WebP file of at most 10 MB. */
final readonly class CoverPicture
{
    public const int MAX_BYTES = 10_485_760;

    private const array EXTENSIONS = [IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_WEBP => 'webp'];

    private function __construct(
        public string $bytes,
        public int $width,
        public int $height,
        public string $extension,
        public string $mediaType,
    ) {}

    /** Null for bytes that are no such picture. */
    public static function of(?string $bytes): ?self
    {
        $size = $bytes === null || strlen($bytes) > self::MAX_BYTES ? false : @getimagesizefromstring($bytes);

        return $size !== false && isset(self::EXTENSIONS[$size[2]])
            ? new self((string) $bytes, $size[0], $size[1], self::EXTENSIONS[$size[2]], image_type_to_mime_type($size[2]))
            : null;
    }

    /** Null for a file that cannot be read or is no such picture. */
    public static function fromFile(string $path): ?self
    {
        $size = is_file($path) && is_readable($path) ? filesize($path) : false;

        return $size === false || $size > self::MAX_BYTES ? null : self::of(file_get_contents($path) ?: null);
    }

    public function hash(): string
    {
        return hash('xxh128', $this->bytes);
    }
}
