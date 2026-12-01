<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transcode\Infrastructure\DiscMenu;

use App\Transcode\Application\DTO\DiscMenu\DiscMenuPresentation;
use App\Transcode\Infrastructure\DiscMenu\DiscMenuPresentationEncoder;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

/** Real FFmpeg joins program stream cells with their own timestamps into one browser video. */
final class DiscMenuPresentationEncoderMediaTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/baander-disc-menu-encode-' . bin2hex(random_bytes(6));
        mkdir($this->directory, 0700);
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->directory);
    }

    public function testCellsWithTheirOwnTimestampsJoinIntoOneSquarePixelVideo(): void
    {
        $first = $this->cell('cell-1.mpg', 0.0);
        // A later cell restarts its clock far from where the first one ended, as authored cells do.
        $second = $this->cell('cell-2.mpg', 3600.0);
        $output = $this->directory . '/presentation-1.mp4';

        $encoded = new DiscMenuPresentationEncoder()->encode(
            new DiscMenuPresentation(1, 'once', '16:9', 720, 480, false),
            [$first, $second],
            $this->directory . '/presentation-1.ffconcat',
            $output,
            static fn (): bool => true,
        );

        self::assertTrue($encoded);
        self::assertFileDoesNotExist($output . '.part');
        self::assertFileDoesNotExist($this->directory . '/presentation-1.ffconcat');
        $probe = $this->runMedia([
            '/usr/bin/ffprobe', '-v', 'error', '-show_entries',
            'format=format_name,duration:stream=codec_type,codec_name,width,height,sample_aspect_ratio,channels',
            '-of', 'json', $output,
        ]);
        $data = json_decode($probe, true, flags: JSON_THROW_ON_ERROR);
        $streams = array_column($data['streams'], null, 'codec_type');
        self::assertSame(['h264', 854, 480], [$streams['video']['codec_name'], $streams['video']['width'], $streams['video']['height']]);
        self::assertSame('1:1', $streams['video']['sample_aspect_ratio'] ?? '1:1');
        self::assertSame(['aac', 2], [$streams['audio']['codec_name'], $streams['audio']['channels']]);
        self::assertEqualsWithDelta(2.0, (float) $data['format']['duration'], 0.3);
    }

    private function cell(string $name, float $timestampOffset): string
    {
        $path = $this->directory . '/' . $name;
        $this->runMedia([
            '/usr/bin/ffmpeg', '-nostdin', '-hide_banner', '-loglevel', 'error', '-y',
            '-f', 'lavfi', '-i', 'testsrc2=size=720x480:rate=30000/1001:duration=1',
            '-f', 'lavfi', '-i', 'sine=frequency=440:sample_rate=48000:duration=1',
            '-c:v', 'mpeg2video', '-aspect', '16:9', '-b:v', '4M',
            '-c:a', 'ac3', '-ac', '2', '-b:a', '192k',
            '-output_ts_offset', (string) $timestampOffset,
            '-f', 'dvd', $path,
        ]);

        return $path;
    }

    /** @param list<string> $arguments */
    private function runMedia(array $arguments): string
    {
        $process = new Process($arguments);
        $process->setTimeout(60);
        $process->run();
        self::assertTrue($process->isSuccessful(), implode(' ', $arguments) . "\n" . $process->getErrorOutput());

        return $process->getOutput();
    }
}
