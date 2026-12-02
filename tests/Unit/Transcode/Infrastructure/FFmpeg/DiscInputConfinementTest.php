<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transcode\Infrastructure\FFmpeg;

use App\Shared\Domain\ValueObject\DiscFormat;
use App\Shared\Domain\ValueObject\DiscTitle;
use App\Shared\Infrastructure\Worker\NativeMediaCommand;
use App\Transcode\Infrastructure\FFmpeg\DiscInputConfinement;
use App\Transcode\Infrastructure\FFmpeg\FFprobeArguments;
use App\Transcode\Infrastructure\FFmpeg\VideoSourceInput;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class DiscInputConfinementTest extends TestCase
{
    public function testACommandOnALibraryFileRunsAsGiven(): void
    {
        $source = VideoSourceInput::file('/media/Heat (1995)/Heat.mkv');
        $command = FFprobeArguments::video($source);

        self::assertSame($command, DiscInputConfinement::command($command, $source, ['/cache/heat']));
    }

    public function testADvdTitleReadsOnlyItsBackupAndWritesOnlyItsOutputDirectories(): void
    {
        $source = VideoSourceInput::disc('/media/Heat (1995)/VIDEO_TS', new DiscTitle(DiscFormat::Dvd, 2));
        $command = ['/usr/bin/ffmpeg', '-f', 'dvdvideo', '-title', '2', '-i', $source->path, '/cache/heat/manifest.mpd'];

        self::assertSame(
            [NativeMediaCommand::CONFINEMENT_LAUNCHER, 'confine', '--read', '/media/Heat (1995)/VIDEO_TS',
                '--write', '/cache/heat', '--write', '/cache/heat/subtitles', '--', ...$command],
            DiscInputConfinement::command($command, $source, ['/cache/heat', '/cache/heat/subtitles', '/cache/heat']),
        );
    }

    public function testABlurayFolderIsReadBeneathTheFolderThatHoldsItsBdmv(): void
    {
        $source = VideoSourceInput::disc('/media/Heat (1995)', new DiscTitle(DiscFormat::Bluray, 801));
        $command = FFprobeArguments::video($source);

        self::assertSame(
            [NativeMediaCommand::CONFINEMENT_LAUNCHER, 'confine', '--read', '/media/Heat (1995)', '--', ...$command],
            DiscInputConfinement::command($command, $source),
        );
        self::assertFalse(NativeMediaCommand::opensDiscInput(['/usr/bin/ffprobe', '-i', '/media/Heat (1995)/Heat.mkv']));
        self::assertTrue(NativeMediaCommand::opensDiscInput($command));
    }

    public function testARelativePathIsRefused(): void
    {
        $source = VideoSourceInput::disc('/media/Heat.iso', new DiscTitle(DiscFormat::Dvd, 1));

        $this->expectException(InvalidArgumentException::class);
        DiscInputConfinement::command(FFprobeArguments::video($source), $source, ['cache/heat']);
    }
}
