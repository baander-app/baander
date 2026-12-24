<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transcode\Infrastructure\FFmpeg\Download;

use App\Shared\Domain\ValueObject\DiscFormat;
use App\Shared\Domain\ValueObject\DiscTitle;
use App\Transcode\Domain\ValueObject\AudioStreamInfo;
use App\Transcode\Infrastructure\FFmpeg\Download\DownloadAudioCommand;
use App\Transcode\Infrastructure\FFmpeg\VideoSourceInput;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DownloadAudioCommandTest extends TestCase
{
    /**
     * A disc title is entered before the video's first frame, and the filters that place a converted
     * track cannot run on a copied one: an output seek cuts it where they would.
     *
     * @return iterable<string, array{VideoSourceInput, float, ?float, ?string}>
     */
    public static function starts(): iterable
    {
        $dvd = VideoSourceInput::disc('/library/film.iso', new DiscTitle(DiscFormat::Dvd, 1), [0.0, 60.0], [['search' => 0.0, 'start' => 0.0], ['search' => 30.0, 'start' => 30.4]]);
        $bluray = VideoSourceInput::disc('/library/film', new DiscTitle(DiscFormat::Bluray, 800), entryPoints: [['offset' => 0, 'start' => 0.0], ['offset' => 6_144, 'start' => 1.0]], keyframeGap: 1.0);

        yield 'a DVD title from its start' => [$dvd, 0.0, null, null];
        yield 'a DVD title after its start' => [$dvd, 0.48, null, '0.480000'];
        yield 'a DVD title after an entry point' => [$dvd, 31.0, null, '0.600000'];
        yield 'a Blu-ray title after its start' => [$bluray, 0.005, 600.0, '0.000000'];
        yield 'a file, which its input seeks' => [VideoSourceInput::file('/library/film.mkv'), 0.48, null, null];
    }

    #[DataProvider('starts')]
    public function testATrackTheDevicePlaysIsCopiedFromWhereTheVideoStarts(VideoSourceInput $source, float $start, ?float $sourceStartTime, ?string $cut): void
    {
        $command = new DownloadAudioCommand()->build($source, self::track(), 0, true, $start, 30.0, '/work/audio-1.mp4', sourceStartTime: $sourceStartTime);

        $codec = array_search('-c:a', $command, true);
        self::assertIsInt($codec);
        self::assertSame(
            ['-c:a', 'copy', ...($cut === null ? [] : ['-ss', $cut]), '-t', '30.000000', '-map_metadata'],
            array_slice($command, $codec, $cut === null ? 5 : 7),
        );
        self::assertNotContains('-af', $command);
    }

    /** An output seek moves the timestamps by the cut alone, so it cannot add a correction of the sound's timing. */
    public function testACorrectedDiscTrackIsConverted(): void
    {
        $source = VideoSourceInput::disc('/library/film.iso', new DiscTitle(DiscFormat::Dvd, 1));

        $command = new DownloadAudioCommand()->build($source, self::track(), 0, true, 0.48, 30.0, '/work/audio-1.mp4', audioOffsetMs: 100);

        self::assertNotContains('copy', $command);
        self::assertContains('-af', $command);
    }

    private static function track(): AudioStreamInfo
    {
        return new AudioStreamInfo('eng', 'ac3', 6, 48_000, 448_000, '', true);
    }
}
