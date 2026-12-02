<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transcode\Infrastructure\DiscMenu;

use App\Transcode\Application\DTO\DiscMenu\DiscMenuPresentation;
use App\Transcode\Infrastructure\DiscMenu\DiscMenuEncodeCache;
use App\Transcode\Infrastructure\DiscMenu\DiscMenuPresentationEncoder;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

/** Real FFmpeg joins program or transport stream cells with their own timestamps into one browser video. */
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
        $first = $this->cell('cell-1.mpg', 0.0, '720x480', ['-f', 'dvd']);
        // A later cell restarts its clock far from where the first one ended, as authored cells do.
        $second = $this->cell('cell-2.mpg', 3600.0, '720x480', ['-f', 'dvd']);

        $streams = $this->encode(new DiscMenuPresentation(1, 'once', '16:9', 720, 480, false), [$first, $second], transport: false);

        self::assertSame(['h264', 854, 480], [$streams['video']['codec_name'], $streams['video']['width'], $streams['video']['height']]);
        self::assertSame('1:1', $streams['video']['sample_aspect_ratio'] ?? '1:1');
    }

    public function testBluRayPlayItemsWithTheirOwnTimestampsJoinIntoOneVideo(): void
    {
        // A Blu-ray runtime captures BDAV transport streams: 192-byte source packets.
        $bdav = ['-f', 'mpegts', '-mpegts_m2ts_mode', '1'];
        $first = $this->cell('cell-1.mpg', 0.0, '1280x720', $bdav);
        $second = $this->cell('cell-2.mpg', 3600.0, '1280x720', $bdav);

        $streams = $this->encode(new DiscMenuPresentation(1, 'once', '16:9', 1280, 720, false), [$first, $second], transport: true);

        self::assertSame(['h264', 1280, 720], [$streams['video']['codec_name'], $streams['video']['width'], $streams['video']['height']]);
    }

    public function testCellsWithTheBytesAndArgumentsOfAnEarlierEncodeReuseIt(): void
    {
        $encoder = new DiscMenuPresentationEncoder(cache: new DiscMenuEncodeCache($this->directory . '/encodes'));
        $wide = new DiscMenuPresentation(1, 'loop', '16:9', 720, 480, false);
        $menu = $this->cell('cell-1.mpg', 0.0, '720x480', ['-f', 'dvd']);
        // The same menu captured again by a later session.
        copy($menu, $this->directory . '/cell-2.mpg');
        $otherMenu = $this->cell('cell-3.mpg', 0.0, '704x480', ['-f', 'dvd']);
        $encode = function (DiscMenuPresentation $presentation, string $cell, int $output) use ($encoder): int {
            $path = sprintf('%s/presentation-%d.mp4', $this->directory, $output);
            self::assertTrue($encoder->encode($presentation, [$cell], $this->directory . '/list.ffconcat', $path, static fn (): bool => true));

            return (int) fileinode($path);
        };

        $first = $encode($wide, $menu, 1);

        self::assertSame($first, $encode($wide, $this->directory . '/cell-2.mpg', 2), 'The same bytes and arguments link the kept encode.');
        self::assertNotSame($first, $encode($wide, $otherMenu, 3), 'Other bytes encode anew.');
        self::assertNotSame($first, $encode(new DiscMenuPresentation(1, 'loop', '4:3', 720, 480, false), $menu, 4), 'Other arguments encode anew.');
    }

    /**
     * Encodes the cells and answers the output's streams by type after checking what both cases share.
     *
     * @param list<string> $cells
     *
     * @return array<string, array<string, mixed>>
     */
    private function encode(DiscMenuPresentation $presentation, array $cells, bool $transport): array
    {
        $output = $this->directory . '/presentation-1.mp4';

        $encoded = new DiscMenuPresentationEncoder()->encode(
            $presentation,
            $cells,
            $this->directory . '/presentation-1.ffconcat',
            $output,
            static fn (): bool => true,
            $transport,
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
        self::assertSame(['aac', 2], [$streams['audio']['codec_name'], $streams['audio']['channels']]);
        self::assertEqualsWithDelta(2.0, (float) $data['format']['duration'], 0.3);

        return $streams;
    }

    /** @param list<string> $container */
    private function cell(string $name, float $timestampOffset, string $size, array $container): string
    {
        $path = $this->directory . '/' . $name;
        $this->runMedia([
            '/usr/bin/ffmpeg', '-nostdin', '-hide_banner', '-loglevel', 'error', '-y',
            '-f', 'lavfi', '-i', 'testsrc2=size=' . $size . ':rate=30000/1001:duration=1',
            '-f', 'lavfi', '-i', 'sine=frequency=440:sample_rate=48000:duration=1',
            '-c:v', 'mpeg2video', '-aspect', '16:9', '-b:v', '4M',
            '-c:a', 'ac3', '-ac', '2', '-b:a', '192k',
            '-output_ts_offset', (string) $timestampOffset,
            ...$container,
            $path,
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
