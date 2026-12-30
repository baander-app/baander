<?php

declare(strict_types=1);

namespace App\Tests\Unit\Media\Infrastructure;

use App\Media\Infrastructure\Mp3FileHead;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class Mp3FileHeadTest extends TestCase
{
    /** MPEG 1, 44.1 kHz, 128 kbit/s, two channels: 417 bytes a frame, and 32 bytes of side information. */
    private const string STEREO = "\xFF\xFB\x90\x00";
    /** MPEG 2, 22.05 kHz, 64 kbit/s, one channel: 208 bytes a frame, and 9 bytes of side information. */
    private const string MONO = "\xFF\xF3\x80\xC0";

    private string $path;

    protected function setUp(): void
    {
        $this->path = (string) tempnam(sys_get_temp_dir(), 'mp3-head-');
    }

    protected function tearDown(): void
    {
        unlink($this->path);
    }

    #[TestWith(['Info', false])]
    #[TestWith(['Xing', true])]
    #[TestWith(['', true])]
    public function testOnlyAConstantBitRateWithALengthHeaderIsExact(string $name, bool $inexact): void
    {
        self::assertSame($inexact, $this->areInexact(self::frame(self::STEREO, 417, 32, $name) . self::frame(self::STEREO, 417, 32)));
        self::assertSame($inexact, $this->areInexact(self::frame(self::MONO, 208, 9, $name) . self::frame(self::MONO, 208, 9)));
    }

    /** @return iterable<string, array{string}> */
    public static function leads(): iterable
    {
        // 2 << 7 | 1 = 257 bytes.
        yield 'a tag' => ["ID3\x04\x00\x00\x00\x00\x02\x01" . str_repeat("\0", 257)];
        yield 'a tag with a footer, and another one' => ["ID3\x04\x00\x10\x00\x00\x00\x05" . str_repeat("\0", 15) . "ID3\x03\x00\x00\x00\x00\x00\x01\0"];
        yield 'padding that looks like a frame' => ["\0\0\xFF\xFB\x90\x00\0\0\0"];
        yield 'a tag over 64 KiB, as one with a cover' => ["ID3\x03\x00\x00\x00\x08\x00\x00" . str_repeat("\xFF\xFB\x90\x00", 32_768)];
    }

    #[DataProvider('leads')]
    public function testTheFirstFrameIsFoundBehindTagsAndPadding(string $lead): void
    {
        $audio = self::frame(self::STEREO, 417, 32, 'Info') . self::frame(self::STEREO, 417, 32);

        self::assertFalse($this->areInexact($lead . $audio));
    }

    /** The check runs in the web server, where nothing else goes on until it ends. */
    public function testAChainOfEmptyTagsEndsTheSearch(): void
    {
        $audio = self::frame(self::STEREO, 417, 32, 'Info') . self::frame(self::STEREO, 417, 32);
        $empty = "ID3\x04\x00\x00\x00\x00\x00\x00";

        self::assertFalse($this->areInexact(str_repeat($empty, 8) . $audio));
        self::assertTrue($this->areInexact(str_repeat($empty, 9) . $audio));
    }

    public function testAFileWithoutAFrameHasNoLengthHeader(): void
    {
        self::assertTrue($this->areInexact('ID3'));
        self::assertTrue($this->areInexact(''));
    }

    public function testAFileThatIsGoneIsLeftToItsDelivery(): void
    {
        self::assertFalse(new Mp3FileHead()->areInexact('/nowhere/part-1.mp3'));
    }

    private function areInexact(string $content): bool
    {
        file_put_contents($this->path, $content);

        return new Mp3FileHead()->areInexact($this->path);
    }

    private static function frame(string $header, int $length, int $sideInformation, string $name = ''): string
    {
        return str_pad($header . str_repeat("\0", $sideInformation) . $name, $length, "\0");
    }
}
