<?php

declare(strict_types=1);

namespace Baander\DevQualification\Tests;

use Baander\DevQualification\Fixtures\Media\BlurayTitleInput;
use Baander\Process\Execution\ProcessResult;
use Baander\Tests\Tooling\Support\DevDataRunner;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class BlurayTitleInputTest extends TestCase
{
    /** A decoded RGB24 frame whose marker pixel at x=160, y=110 has these channel values. */
    private static function frame(int $red, int $green, int $blue): string
    {
        return substr_replace(str_repeat("\0", 1920 * 1080 * 3), pack('C3', $red, $green, $blue), (110 * 1920 + 160) * 3, 3);
    }

    /**
     * The frames of the three chapters, red, green and blue marked, in the order the check seeks them.
     *
     * @return list<string>
     */
    private static function chapters(): array
    {
        return [self::frame(200, 10, 10), self::frame(10, 200, 10), self::frame(10, 10, 200)];
    }

    /**
     * The frame a decode returns: the chapter at the decode's seek position.
     *
     * @param list<string> $arguments
     * @param list<string> $chapters
     */
    private static function chapter(array $arguments, array $chapters): string
    {
        $position = $arguments[(int) array_search('-ss', $arguments, true) + 1];
        return $chapters[(int) array_search($position, ['0', '4.2', '8.2'], true)];
    }

    /**
     * Answers each decode like the disc-capable FFmpeg on the fixture: the first playlist shows
     * its chapter's frame, and any other selection fails.
     */
    private static function ffmpeg(): DevDataRunner
    {
        $chapters = self::chapters();
        return new DevDataRunner(static function (array $arguments) use ($chapters): ProcessResult {
            $playlist = array_search('-playlist', $arguments, true);
            if ($playlist === false || $arguments[$playlist + 1] !== '1') {
                return new ProcessResult(1, null, false, false, '', 'no such playlist', 0);
            }
            return DevDataRunner::result(self::chapter($arguments, $chapters));
        });
    }

    public function testFolderAndIsoDecodeTheSameMarkedFrameAtEachChapter(): void
    {
        $runner = self::ffmpeg();

        $this->expectOutputString(
            "Folder and ISO decoded the same playlist frame at 0s.\n"
            . "Folder and ISO decoded the same playlist frame at 4.2s.\n"
            . "Folder and ISO decoded the same playlist frame at 8.2s.\n"
            . "Implicit short-playlist and explicit missing-playlist checks passed.\n",
        );
        new BlurayTitleInput($runner, '/opt/ffmpeg/bin/ffmpeg')->check('/fixtures/hdmv', '/fixtures/hdmv.iso');
        self::assertCount(8, $runner->calls);
        self::assertSame(
            ['/opt/ffmpeg/bin/ffmpeg', '-nostdin', '-hide_banner', '-loglevel', 'error', '-threads', '2', '-ss', '0',
                '-protocol_whitelist', 'file,bluray', '-format_whitelist', 'mpegts', '-playlist', '1', '-i', 'bluray:/fixtures/hdmv',
                '-map', '0:v:0', '-an', '-frames:v', '1', '-filter_threads', '1', '-pix_fmt', 'rgb24', '-threads', '1', '-f', 'rawvideo', 'pipe:1'],
            $runner->calls[0]['arguments'],
        );
        self::assertSame(60.0, $runner->calls[0]['timeout']);
        self::assertSame(['-ss', '0', '-protocol_whitelist', 'file,bluray', '-format_whitelist', 'mpegts', '-i', 'bluray:/fixtures/hdmv.iso'], array_slice($runner->calls[6]['arguments'], 7, 8));
        self::assertSame(['-playlist', '99999'], array_slice($runner->calls[7]['arguments'], 13, 2));
    }

    public function testAMarkerOutsideItsChaptersChannelFails(): void
    {
        $this->expectExceptionObject(new RuntimeException('Unexpected chapter marker at 4.2s: [200, 200, 10]'));
        BlurayTitleInput::marker(self::frame(200, 200, 10), 1, '4.2');
    }

    public function testADimMarkerFails(): void
    {
        $this->expectExceptionObject(new RuntimeException('Unexpected chapter marker at 0s: [179, 0, 0]'));
        BlurayTitleInput::marker(self::frame(179, 0, 0), 0, '0');
    }

    public function testFolderAndIsoFramesMustMatch(): void
    {
        $red = self::frame(200, 10, 10);
        $runner = new DevDataRunner(static fn(array $arguments): string => in_array('bluray:/fixtures/hdmv.iso', $arguments, true) ? self::frame(201, 10, 10) : $red);

        $this->expectExceptionObject(new RuntimeException('Folder and ISO frames differ at 0s.'));
        new BlurayTitleInput($runner, '/opt/ffmpeg/bin/ffmpeg')->check('/fixtures/hdmv', '/fixtures/hdmv.iso');
    }

    public function testAShortDecodeFailsWithItsSource(): void
    {
        $runner = new DevDataRunner(static fn(): string => 'short');

        $this->expectExceptionObject(new RuntimeException('/fixtures/hdmv at 0s returned an unexpected frame size.'));
        new BlurayTitleInput($runner, '/opt/ffmpeg/bin/ffmpeg')->check('/fixtures/hdmv', '/fixtures/hdmv.iso');
    }

    public function testImplicitSelectionOfAShortPlaylistMustFail(): void
    {
        $chapters = self::chapters();
        $runner = new DevDataRunner(static fn(array $arguments): string => self::chapter($arguments, $chapters));

        $this->expectExceptionObject(new RuntimeException('Implicit selection accepted a disc without a long playlist.'));
        $this->expectOutputRegex('/at 8\.2s\.\n$/');
        new BlurayTitleInput($runner, '/opt/ffmpeg/bin/ffmpeg')->check('/fixtures/hdmv', '/fixtures/hdmv.iso');
    }
}
