<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transcode\Infrastructure\DiscMenu;

use App\Transcode\Application\DTO\DiscMenu\DiscMenuPresentation;
use App\Transcode\Infrastructure\DiscMenu\DiscMenuPresentationEncoder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DiscMenuPresentationEncoderTest extends TestCase
{
    public function testTheEncodeJoinsTheCellsThroughAWhitelistedConcatInput(): void
    {
        $presentation = new DiscMenuPresentation(1, 'loop', '16:9', 720, 480, false);

        self::assertSame(
            [
                '/usr/bin/ffmpeg', '-nostdin', '-hide_banner', '-nostats', '-loglevel', 'error', '-y',
                '-threads', '2', '-filter_threads', '1', '-filter_complex_threads', '1',
                '-format_whitelist', 'concat,mpeg', '-protocol_whitelist', 'file', '-f', 'concat', '-safe', '0',
                '-i', '/convert/menus/session/presentation-1.ffconcat',
                '-map', '0:v:0', '-map', '0:a:0?',
                '-vf', 'yadif=deint=interlaced,scale=854:480,setsar=1',
                '-c:v', 'libx264', '-preset', 'veryfast', '-crf', '20', '-pix_fmt', 'yuv420p', '-threads:v', '2',
                '-c:a', 'aac', '-ac', '2', '-b:a', '192k', '-threads:a', '1',
                '-movflags', '+faststart', '-f', 'mp4', '/convert/menus/session/presentation-1.mp4.part',
            ],
            new DiscMenuPresentationEncoder()->arguments(
                $presentation,
                '/convert/menus/session/presentation-1.ffconcat',
                '/convert/menus/session/presentation-1.mp4.part',
            ),
        );
    }

    public function testBluRayPlayItemsAreReadAsTransportStreams(): void
    {
        $arguments = new DiscMenuPresentationEncoder()->arguments(
            new DiscMenuPresentation(1, 'loop', '16:9', 1920, 1080, false),
            '/convert/list.ffconcat',
            '/convert/presentation.mp4.part',
            transport: true,
        );

        $input = array_search('-format_whitelist', $arguments, true);
        self::assertSame(
            ['-format_whitelist', 'concat,mpegts', '-protocol_whitelist', 'file', '-f', 'concat', '-safe', '0', '-i', '/convert/list.ffconcat'],
            array_slice($arguments, (int) $input, 10),
            'The list names its play items by absolute path, which the concat demuxer refuses in safe mode.',
        );
        self::assertSame('yadif=deint=interlaced,scale=1920:1080,setsar=1', $arguments[array_search('-vf', $arguments, true) + 1]);
    }

    #[DataProvider('codedFrames')]
    public function testTheCodedFrameScalesToSquarePixelsAtItsDisplayAspect(string $aspect, int $width, int $height, string $scale): void
    {
        $arguments = new DiscMenuPresentationEncoder()->arguments(
            new DiscMenuPresentation(1, 'still', $aspect, $width, $height, false),
            '/convert/list.ffconcat',
            '/convert/presentation.mp4.part',
        );

        self::assertSame('yadif=deint=interlaced,' . $scale . ',setsar=1', $arguments[array_search('-vf', $arguments, true) + 1]);
    }

    /** @return iterable<string, array{string, int, int, string}> */
    public static function codedFrames(): iterable
    {
        yield 'NTSC widescreen' => ['16:9', 720, 480, 'scale=854:480'];
        yield 'NTSC full frame' => ['4:3', 720, 480, 'scale=640:480'];
        yield 'PAL widescreen' => ['16:9', 720, 576, 'scale=1024:576'];
        yield 'PAL full frame' => ['4:3', 720, 576, 'scale=768:576'];
    }
}
