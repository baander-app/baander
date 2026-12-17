<?php

declare(strict_types=1);

namespace App\Tests\Unit\Download\Domain\Model;

use App\Download\Domain\Model\DownloadSelection;
use App\Download\Domain\Model\RateMode;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DownloadSelectionTest extends TestCase
{
    public function testAStoredSelectionReadsBackAsItWasMade(): void
    {
        $converted = DownloadSelection::converted('1080p', 'hevc', RateMode::Size, 2_000, [1, 2], [3], 4, true);

        self::assertEquals($converted, DownloadSelection::fromArray($converted->toArray()));
        self::assertEquals(DownloadSelection::original(), DownloadSelection::fromArray(DownloadSelection::original()->toArray()));
    }

    /** @return iterable<string, array{\Closure(): DownloadSelection}> */
    public static function brokenConversions(): iterable
    {
        yield 'no audio track' => [static fn (): DownloadSelection => DownloadSelection::converted('720p', 'h264', RateMode::Quality, 23, [])];
        yield 'a rate of zero' => [static fn (): DownloadSelection => DownloadSelection::converted('720p', 'h264', RateMode::Bitrate, 0, [1])];
        yield 'a blank codec' => [static fn (): DownloadSelection => DownloadSelection::converted('720p', ' ', RateMode::Quality, 23, [1])];
        yield 'a stream as audio and subtitles' => [static fn (): DownloadSelection => DownloadSelection::converted('720p', 'h264', RateMode::Quality, 23, [1], [1])];
        yield 'a burnt-in stream also carried as a track' => [static fn (): DownloadSelection => DownloadSelection::converted('720p', 'h264', RateMode::Quality, 23, [1], [2], 2)];
        yield 'a negative stream' => [static fn (): DownloadSelection => DownloadSelection::converted('720p', 'h264', RateMode::Quality, 23, [-1])];
    }

    /** @param \Closure(): DownloadSelection $conversion */
    #[DataProvider('brokenConversions')]
    public function testAConversionThatBreaksAnInvariantIsRefused(\Closure $conversion): void
    {
        $this->expectException(InvalidArgumentException::class);
        $conversion();
    }
}
