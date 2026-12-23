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
        $converted = DownloadSelection::converted('1080p', 'hevc', RateMode::Size, 2_000, [1, 2], ['s3', 'x9f'], 's4', true, [2]);

        self::assertEquals($converted, DownloadSelection::fromArray($converted->toArray()));
        self::assertEquals(DownloadSelection::original(), DownloadSelection::fromArray(DownloadSelection::original()->toArray()));
    }

    public function testTheCopiedStreamsAreThoseItCarriesOfTheOnesThatCanBeCopied(): void
    {
        $selection = DownloadSelection::converted('1080p', 'hevc', RateMode::Quality, 3, [4, 1, 2], copiedAudioStreams: [2]);

        self::assertSame([4, 1], $selection->copying([1, 3, 4])->copiedAudioStreams);
        self::assertSame([4, 1, 2], $selection->copying([1])->audioStreams);
    }

    /** @return iterable<string, array{\Closure(): DownloadSelection}> */
    public static function brokenConversions(): iterable
    {
        yield 'a rate of zero' => [static fn (): DownloadSelection => DownloadSelection::converted('720p', 'h264', RateMode::Bitrate, 0, [1])];
        yield 'a blank codec' => [static fn (): DownloadSelection => DownloadSelection::converted('720p', ' ', RateMode::Quality, 23, [1])];
        yield 'an audio stream twice' => [static fn (): DownloadSelection => DownloadSelection::converted('720p', 'h264', RateMode::Quality, 23, [1, 1])];
        yield 'a copied stream it does not carry' => [static fn (): DownloadSelection => DownloadSelection::converted('720p', 'h264', RateMode::Quality, 23, [1], copiedAudioStreams: [2])];
        yield 'a subtitle twice' => [static fn (): DownloadSelection => DownloadSelection::converted('720p', 'h264', RateMode::Quality, 23, [1], ['s2', 's2'])];
        yield 'a burnt-in subtitle also carried as a track' => [static fn (): DownloadSelection => DownloadSelection::converted('720p', 'h264', RateMode::Quality, 23, [1], ['s2'], 's2')];
        yield 'a blank subtitle' => [static fn (): DownloadSelection => DownloadSelection::converted('720p', 'h264', RateMode::Quality, 23, [1], [' '])];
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
