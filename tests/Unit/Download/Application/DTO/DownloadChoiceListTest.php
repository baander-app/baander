<?php

declare(strict_types=1);

namespace App\Tests\Unit\Download\Application\DTO;

use App\Download\Application\DTO\DownloadChoiceList;
use App\Download\Application\DTO\DownloadChoiceReason;
use App\Download\Domain\Model\DownloadSelection;
use App\Download\Domain\Model\RateMode;
use App\Shared\Domain\Model\PublicId;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DownloadChoiceListTest extends TestCase
{
    /** @return iterable<string, array{list<string>, ?string}> the soft tracks and the burned-in one */
    public static function offeredSubtitles(): iterable
    {
        yield 'none' => [[], null];
        yield 'text tracks of the file and beside it' => [['x3f', 's2'], null];
        yield 'a text track burned in' => [['x3f'], 's2'];
        yield 'an image track burned in' => [['s2'], 's3'];
    }

    /** @param list<string> $soft */
    #[DataProvider('offeredSubtitles')]
    public function testASubtitleTrackIsTakenAsTheChoicesDeliverIt(array $soft, ?string $burnedIn): void
    {
        self::assertNull(self::choices()->refusalFor(self::selection(subtitles: $soft, burnIn: $burnedIn)));
    }

    /** @return iterable<string, array{DownloadSelection}> */
    public static function impossible(): iterable
    {
        yield 'an unknown audio track' => [self::selection(audio: [1, 7])];
        yield 'no audio of a video that has some' => [self::selection(audio: [])];
        yield 'an unknown soft subtitle' => [self::selection(subtitles: ['s9'])];
        yield 'an unknown burned-in subtitle' => [self::selection(burnIn: 's9')];
        yield 'an image subtitle as a soft track' => [self::selection(subtitles: ['s3'])];
        yield 'an unknown resolution' => [self::selection(resolution: '9000p')];
    }

    #[DataProvider('impossible')]
    public function testASelectionOfWhatTheVideoDoesNotHaveIsNoSelectionOfIt(DownloadSelection $selection): void
    {
        $this->expectException(InvalidArgumentException::class);
        self::choices()->refusalFor($selection);
    }

    public function testAVideoWithoutAudioIsConvertedWithoutAudio(): void
    {
        self::assertNull(self::choices(audioTracks: [])->refusalFor(self::selection(audio: [])));
    }

    public function testTheRateModesReasonIsTheSelections(): void
    {
        self::assertSame(DownloadChoiceReason::DurationUnknown, self::choices()->refusalFor(self::selection(mode: RateMode::Bitrate)));
    }

    public function testTheCopiedTracksAreThoseTheChoicesCopy(): void
    {
        self::assertSame([4], self::choices()->copiedAudio());
    }

    /**
     * @param list<int> $audio
     * @param list<string> $subtitles
     */
    private static function selection(string $resolution = '720p', RateMode $mode = RateMode::Quality, array $audio = [1], array $subtitles = [], ?string $burnIn = null): DownloadSelection
    {
        return DownloadSelection::converted($resolution, 'h264', $mode, 3, $audio, $subtitles, $burnIn);
    }

    /** @param ?list<array{streamIndex: int, codec: ?string, channels: ?int, language: ?string, title: ?string, default: bool, action: 'copy'|'convert'}> $audioTracks */
    private static function choices(?array $audioTracks = null): DownloadChoiceList
    {
        $audio = ['codec' => 'aac', 'channels' => 2, 'language' => 'eng', 'title' => null, 'default' => false];
        $subtitle = ['language' => 'eng', 'title' => '', 'default' => false, 'forced' => false, 'sdh' => false];
        $modes = ['quality' => null, 'bitrate' => DownloadChoiceReason::DurationUnknown, 'size' => null];

        return new DownloadChoiceList(
            new PublicId(),
            null,
            [['id' => '720p', 'width' => 1280, 'height' => 720, 'reason' => null]],
            [['codec' => 'h264', 'reason' => null, 'rateModes' => $modes, 'hdr' => ['reason' => DownloadChoiceReason::ServerCannotEncode, 'rateModes' => []]]],
            $audioTracks ?? [['streamIndex' => 1, 'action' => 'convert', ...$audio], ['streamIndex' => 4, 'action' => 'copy', ...$audio]],
            [
                ['key' => 's2', 'codec' => 'subrip', 'delivery' => 'soft', 'reason' => null, ...$subtitle],
                ['key' => 's3', 'codec' => 'hdmv_pgs_subtitle', 'delivery' => 'burn_in', 'reason' => DownloadChoiceReason::ImageSubtitle, ...$subtitle],
                ['key' => 'x3f', 'codec' => 'webvtt', 'delivery' => 'soft', 'reason' => null, ...$subtitle],
            ],
        );
    }
}
