<?php

declare(strict_types=1);

namespace App\Tests\Unit\Metadata\Infrastructure\Reader;

use App\Tests\Support\Metadata\MetadataReaderFixture;
use PHPUnit\Framework\TestCase;

/** The import reads files through a stream wrapper, of which one fread() gives at most 8,192 bytes. */
final class TagsLongerThanAReadBufferTest extends TestCase
{
    private const int COVER_LENGTH = 200_000;

    public function testASongWithACoverKeepsItsTags(): void
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'baander-cover-');
        file_put_contents($path, self::id3(
            self::frame('TIT2', "\x03Harbour Lights"),
            self::frame('APIC', "\0image/jpeg\0\x03\0\xFF\xD8\xFF" . str_repeat('c', self::COVER_LENGTH - 3)),
            self::frame('TALB', "\x03Low Water"),
        ) . "\xFF\xFB\x90\x64" . str_repeat("\0", 413));

        try {
            $realPath = (string) realpath($path);
            $metadata = MetadataReaderFixture::contentReader()->readMetadata($realPath);
        } finally {
            unlink($path);
        }

        self::assertSame('Harbour Lights', $metadata?->getTitle());
        self::assertSame('Low Water', $metadata->getAlbum());
        self::assertSame(self::COVER_LENGTH, $metadata->getPictures()[0]->getImageSize());
    }

    private static function id3(string ...$frames): string
    {
        $tag = implode('', $frames);

        return "ID3\x04\0\0" . self::syncSafe(strlen($tag)) . $tag;
    }

    private static function frame(string $name, string $data): string
    {
        return $name . self::syncSafe(strlen($data)) . "\0\0" . $data;
    }

    private static function syncSafe(int $size): string
    {
        return pack('C4', $size >> 21 & 127, $size >> 14 & 127, $size >> 7 & 127, $size & 127);
    }
}
