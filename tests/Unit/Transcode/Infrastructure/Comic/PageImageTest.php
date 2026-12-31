<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transcode\Infrastructure\Comic;

use App\Tests\Fixtures\Comic\SampleComic;
use App\Transcode\Application\Port\Document\PageSize;
use App\Transcode\Infrastructure\Comic\PageFormat;
use App\Transcode\Infrastructure\Comic\PageImage;
use App\Transcode\Infrastructure\FFmpeg\FFmpegArguments;
use App\Transcode\Infrastructure\FFmpeg\FFmpegInputKind;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class PageImageTest extends TestCase
{
    private string $file;

    protected function setUp(): void
    {
        $this->file = (string) tempnam(sys_get_temp_dir(), 'baander-page-image-');
    }

    protected function tearDown(): void
    {
        unlink($this->file);
    }

    #[TestWith(['jpg', 'jpeg_pipe', true])]
    #[TestWith(['png', 'png_pipe', false])]
    #[TestWith(['gif', 'gif', false])]
    #[TestWith(['webp', 'webp_pipe', false])]
    #[TestWith(['bmp', 'bmp_pipe', true])]
    public function testAPictureIsReadByTheDemuxerOfItsSignature(string $format, string $demuxer, bool $isOpaque): void
    {
        file_put_contents($this->file, SampleComic::page($format, 30, 20, 200, 0, 0));

        $read = PageFormat::of($this->file);

        self::assertNotNull($read);
        self::assertEquals(new PageSize(30, 20), PageImage::of($this->file, $read)?->size);
        self::assertSame([$demuxer, $isOpaque], [$read->demuxer(), $read->isOpaque()]);
        self::assertSame(
            ['-format_whitelist', $demuxer, '-protocol_whitelist', 'file', '-f', $demuxer, '-i', $this->file],
            FFmpegArguments::comicPageClause($this->file, $demuxer),
        );
    }

    public function testAPlaylistIsNoPicture(): void
    {
        file_put_contents($this->file, "#EXTM3U\n#EXTINF:1,\nfile:///etc/passwd\n");

        self::assertNull(PageFormat::of($this->file));
    }

    #[TestWith([1, false])]
    #[TestWith([5, false])]
    #[TestWith([6, true])]
    #[TestWith([7, true])]
    public function testATiffThatHoldsJpegDataCannotBeDrawn(int $compression, bool $isUndrawable): void
    {
        foreach (['II*' . "\0" => ['v', 'V'], 'MM' . "\0*" => ['n', 'N']] as $signature => [$short, $long]) {
            $field = static fn(int $tag, int $value): string => pack($short, $tag) . pack($short, 3) . pack($long, 1) . pack($short, $value) . "\0\0";
            file_put_contents($this->file, $signature . pack($long, 12) . 'data' . pack($short, 2) . $field(256, 30) . $field(259, $compression) . pack($long, 0));

            self::assertSame(PageFormat::Tiff, PageFormat::of($this->file));
            self::assertSame($isUndrawable, PageImage::isUndrawableTiff($this->file));
        }
    }

    public function testATiffThatPointsBehindItsEndIsNoError(): void
    {
        file_put_contents($this->file, "II*\0" . pack('V', 0xFFFFFFFF));

        self::assertFalse(PageImage::isUndrawableTiff($this->file));
    }

    public function testEveryDemuxerOfAPageIsAllowedAndNoOther(): void
    {
        self::assertEqualsCanonicalizing(
            explode(',', (string) FFmpegInputKind::ComicPage->formatWhitelist()),
            array_map(static fn(PageFormat $format): string => $format->demuxer(), PageFormat::cases()),
        );
    }

    #[TestWith(['hls'])]
    #[TestWith(['image2'])]
    #[TestWith([''])]
    public function testNoOtherDemuxerOpensAPage(string $demuxer): void
    {
        $this->expectException(InvalidArgumentException::class);

        FFmpegArguments::comicPageClause($this->file, $demuxer);
    }

    public function testAPageOpensOnlyWithItsDemuxerNamed(): void
    {
        $this->expectException(InvalidArgumentException::class);

        FFmpegArguments::inputClause($this->file, FFmpegInputKind::ComicPage);
    }
}
