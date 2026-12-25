<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transcode\Infrastructure\Preview;

use App\Shared\Infrastructure\Worker\NativeExecutionClientInterface;
use App\Shared\Infrastructure\Worker\NativeExecutionHandle;
use App\Transcode\Application\Command\PrepareTimelinePreview;
use App\Transcode\Domain\ValueObject\ColorSpace;
use App\Transcode\Infrastructure\FFmpeg\ProcessExecutor;
use App\Transcode\Infrastructure\Preview\TimelinePreviewSheet;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;

final class TimelinePreviewSheetTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        // A percent sign starts a number in the pattern that names the pictures for FFmpeg, and brackets a set in glob()'s.
        $this->directory = sys_get_temp_dir() . '/baander-sheet-100%d-[1]-' . bin2hex(random_bytes(6));
        mkdir($this->directory);
    }

    protected function tearDown(): void
    {
        ProcessExecutor::configureNativeExecution(null);
        array_map(fn (string $file): bool => unlink($this->directory . '/' . $file), $this->files('*'));
        rmdir($this->directory);
    }

    public function testAShortFilmShowsTheMiddleOfEveryCellAlthoughItsOnlyKeyframeIsTheFirst(): void
    {
        $film = $this->film(48, keyframes: 1000);

        self::assertTrue($this->sheet($film, 48.0)->draw(60, static fn (): bool => true));

        // Cells of 9.6 seconds, five beside each other; each second is four levels brighter.
        self::assertEqualsWithDelta([4, 14, 24, 33, 43], $this->seconds('sheet.jpg', 5), 1);
        self::assertSame([1600, 90], array_slice((array) getimagesize($this->directory . '/sheet.jpg'), 0, 2));
        self::assertSame(['film.mp4', 'sheet.jpg'], $this->files('*'));
    }

    public function testALongFilmShowsTheKeyframeBeforeTheMiddleOfACell(): void
    {
        $sheet = $this->sheet($this->film(60, keyframes: 7), 1100.0);

        for ($turn = 1; $turn <= 3; $turn++) {
            self::assertFalse($sheet->draw(0, static fn (): bool => true));
            self::assertCount($turn, $this->files('sheet.*.jpeg'), 'A turn without time makes one picture.');
        }

        // The middles lie at 5.5, 16.5 and 27.5 seconds, the keyframes at every seventh.
        $shown = array_map(fn (int $cell): int => $this->seconds("sheet.00{$cell}.jpeg", 1)[0], [0, 1, 2]);
        self::assertEqualsWithDelta([0, 14, 21], $shown, 1);
    }

    public function testTheTimesCountFromTheStartOfTheFilm(): void
    {
        $film = $this->film(20, keyframes: 1, offset: 100);

        self::assertTrue($this->sheet($film, 20.0, origin: 100.0)->draw(60, static fn (): bool => true));

        self::assertEqualsWithDelta([5, 15], $this->seconds('sheet.jpg', 2), 1);
    }

    public function testCellsPastTheEndOfACutFileRepeatTheLastPicture(): void
    {
        $film = $this->film(60, keyframes: 5);
        file_put_contents($film, substr((string) file_get_contents($film), 0, (int) (filesize($film) * 0.6)));

        self::assertTrue($this->sheet($film, 60.0)->draw(60, static fn (): bool => true));

        $seconds = $this->seconds('sheet.jpg', 6);
        self::assertEqualsWithDelta([5, 15, 25], array_slice($seconds, 0, 3), 1);
        self::assertGreaterThanOrEqual($seconds[2], $seconds[4]);
        self::assertSame($seconds[4], $seconds[5]);
    }

    public function testAnHdrPictureIsMappedToOrdinaryColours(): void
    {
        $film = $this->directory . '/hdr.mkv';
        $this->encode(['-f', 'lavfi', '-i', 'color=c=0x808080:s=320x180:r=2:d=2', '-vf', 'setparams=color_primaries=bt2020:color_trc=smpte2084:colorspace=bt2020nc:range=tv,format=yuv420p10le', '-c:v', 'libx265', '-x265-params', 'log-level=none', $film]);
        $brightness = function (?ColorSpace $hdr) use ($film): int {
            self::assertTrue($this->sheet($film, 2.0, hdr: $hdr)->draw(60, static fn (): bool => true));

            return $this->brightness('sheet.jpg', 1)[0];
        };

        $mapped = $brightness(ColorSpace::bt2020Pq());
        self::assertGreaterThan($brightness(null) + 15, $mapped);
    }

    /**
     * Scaled into a cell, one is 67 lines high and the other 51 wide; a picture in 4:2:0 has even sides.
     *
     * @param string $picture an area inside the picture in the cell, `width:height:x:y`
     * @param string $bar an area beside it
     */
    #[TestWith(['1600x670', 'smpte2084', '60:20:50:33', '160:6:0:0'])]
    #[TestWith(['540x960', 'arib-std-b67', '20:80:70:5', '40:90:0:0'])]
    public function testAnHdrFilmOfAnotherShapeWithoutColourNamesInItsStreamGetsASheet(string $size, string $transfer, string $picture, string $bar): void
    {
        $film = $this->directory . '/hdr.mp4';
        $this->encode(['-f', 'lavfi', '-i', "color=c=white:s={$size}:r=2:d=2", '-pix_fmt', 'yuv420p10le', '-c:v', 'libx265', '-x265-params', 'log-level=none', '-tag:v', 'hvc1', $film]);

        self::assertTrue($this->sheet($film, 2.0, hdr: ColorSpace::fromProbeValues(null, $transfer, null))->draw(60, static fn (): bool => true));

        self::assertGreaterThan(80, $this->brightness('sheet.jpg', 1, $picture)[0]);
        self::assertLessThan(20, $this->brightness('sheet.jpg', 1, $bar)[0]);
    }

    public function testAPictureThatWentMissingIsDrawnAgainInItsPlace(): void
    {
        $sheet = $this->sheet($this->film(60, keyframes: 1), 60.0);
        for ($turn = 1; $turn <= 4; $turn++) {
            self::assertFalse($sheet->draw(0, static fn (): bool => true));
        }
        unlink($this->directory . '/sheet.000.jpeg');
        unlink($this->directory . '/sheet.002.jpeg');

        self::assertTrue($sheet->draw(60, static fn (): bool => true));

        self::assertEqualsWithDelta([5, 15, 25, 35, 45, 55], $this->seconds('sheet.jpg', 6), 1);
    }

    /** FFmpeg reads an AVI without an index from its beginning, wherever it was sent. */
    public function testAFilmInWhichFFmpegCannotSeekGetsNoSheetOfItsFirstPicture(): void
    {
        $film = $this->directory . '/film.avi';
        $this->encode(['-f', 'lavfi', '-i', 'testsrc2=s=160x90:r=1:d=1100', '-c:v', 'mpeg4', '-g', '5', $film]);
        file_put_contents($film, substr((string) file_get_contents($film), 0, (int) strrpos((string) file_get_contents($film), 'idx1')));

        $this->expectException(UnrecoverableMessageHandlingException::class);
        $this->sheet($film, 1100.0)->draw(60, static fn (): bool => true);
    }

    public function testAFilmWithoutAnyKeyframeAfterItsFirstPictureGetsNoSheetOfIt(): void
    {
        $commands = $this->answers(static fn (array $command): ?string => $command[array_search('-ss', $command, true) + 1] === '5.500000' ? null : 'No picture.');

        try {
            $this->sheet($this->directory . '/film', 1100.0)->draw(60, static fn (): bool => true);
            self::fail('A sheet of one repeated picture was drawn.');
        } catch (UnrecoverableMessageHandlingException) {
            self::assertCount(6, $commands, 'The film may be damaged in one place, but not in every one.');
        }
    }

    public function testAFilmOfNarrowPixelsKeepsItsShape(): void
    {
        $film = $this->directory . '/wide.mkv';
        $this->encode(['-f', 'lavfi', '-i', 'color=c=white:s=720x576:r=2:d=2,setsar=64/45', '-c:v', 'mpeg4', $film]);

        self::assertTrue($this->sheet($film, 2.0)->draw(60, static fn (): bool => true));

        self::assertGreaterThan(200, $this->brightness('sheet.jpg', 1, '8:80:2:5')[0], 'A 16:9 picture leaves no bars at its sides.');
    }

    public function testAPictureThatTakesTooLongToDecodeBecomesTheKeyframeBeforeIt(): void
    {
        $commands = $this->answers(static fn (array $command): ?string => in_array('-skip_frame', $command, true) || in_array('-map', $command, true) === false ? null : 'Native execution deadline exceeded.');

        self::assertTrue($this->sheet($this->directory . '/film', 15.0)->draw(60, static fn (): bool => true));

        self::assertSame([[3, false], [30, true], [3, false], [30, true], [30, false]], array_map(static fn (array $run): array => [$run[1], in_array('-skip_frame', $run[0], true)], $commands->getArrayCopy()));
    }

    public function testAKeyframeThatTakesTooLongEndsTheSheet(): void
    {
        $commands = $this->answers(static fn (array $command): ?string => str_ends_with($command[array_search('-ss', $command, true) + 1], '16.500000') ? 'Native execution deadline exceeded.' : null);
        $sheet = $this->sheet($this->directory . '/film', 1100.0);

        try {
            $sheet->draw(60, static fn (): bool => true);
            self::fail('Every later cell would have taken as long.');
        } catch (UnrecoverableMessageHandlingException) {
            self::assertCount(2, $commands);
            self::assertSame(['sheet.000.jpeg'], $this->files('sheet.*'));
        }
    }

    public function testNoPictureIsRepeatedOnceTheFilmIsGone(): void
    {
        $this->answers(static fn (array $command): ?string => null);
        $first = $this->directory . '/sheet.000.jpeg';

        try {
            $this->sheet($this->directory . '/film', 15.0)->draw(60, static fn (): bool => !is_file($first));
            self::fail('The sheet of a changed film was drawn.');
        } catch (\RuntimeException) {
            self::assertSame(['sheet.000.jpeg'], $this->files('sheet.*'));
        }
    }

    private function sheet(string $film, float $duration, float $origin = 0.0, ?ColorSpace $hdr = null): TimelinePreviewSheet
    {
        return new TimelinePreviewSheet(new PrepareTimelinePreview($film, 'identity', $duration, $origin, 'hash', 0, $hdr?->jsonSerialize()), $this->directory . '/sheet');
    }

    /** @return list<string> the names in the directory that match a shell pattern */
    private function files(string $pattern): array
    {
        $names = array_diff((array) scandir($this->directory), ['.', '..']);

        return array_values(array_filter($names, static fn (string $name): bool => fnmatch($pattern, $name)));
    }

    /** A film of one picture a second, each four levels brighter than the one before. */
    private function film(int $seconds, int $keyframes, int $offset = 0): string
    {
        $path = $this->directory . '/film.mp4';
        $this->encode([
            '-f', 'lavfi', '-i', "color=s=160x90:r=1:d={$seconds},format=gray,geq=lum='4*N'", '-pix_fmt', 'yuv420p',
            '-c:v', 'mpeg4', '-q:v', '2', '-g', (string) $keyframes, '-sc_threshold', '1000000000', '-movflags', '+faststart', '-output_ts_offset', (string) $offset, $path,
        ]);

        return $path;
    }

    /** @return list<int> the second of the film each of the first cells shows */
    private function seconds(string $picture, int $cells): array
    {
        return array_map(static fn (int $level): int => (int) round($level / 4), $this->brightness($picture, $cells));
    }

    /** @return list<int> the brightness in the middle of each of the first cells */
    private function brightness(string $picture, int $cells, string $area = '80:40:40:25'): array
    {
        return array_map(function (int $cell) use ($picture, $area): int {
            [$width, $height, $x, $y] = array_map(intval(...), explode(':', $area));
            $crop = sprintf('crop=%d:%d:%d:%d,scale=1:1:flags=area,format=gray', $width, $height, 160 * $cell + $x, $y);
            $result = ProcessExecutor::exec(['/usr/bin/ffmpeg', '-v', 'error', '-i', $this->directory . '/' . $picture, '-vf', $crop, '-f', 'rawvideo', '-']);
            self::assertSame(1, strlen($result['output']), $result['error']);

            return ord($result['output']);
        }, range(0, $cells - 1));
    }

    /**
     * Answers every command: with an error, or with a picture for null.
     *
     * @param \Closure(array<mixed>): ?string $answer
     * @return \ArrayObject<int, array{array<mixed>, int}> the commands and their time limits
     */
    private function answers(\Closure $answer): \ArrayObject
    {
        /** @var \ArrayObject<int, array{array<mixed>, int}> $commands */
        $commands = new \ArrayObject();
        $client = $this->createStub(NativeExecutionClientInterface::class);
        $submit = static function (array $command, float $seconds) use ($commands, $answer): NativeExecutionHandle {
            $commands[] = [$command, (int) $seconds];
            if ($answer($command) === null) {
                file_put_contents($command[count($command) - 1], 'picture');
            }

            return new NativeExecutionHandle(str_repeat('a', 64), 1);
        };
        $client->method('submit')->willReturnCallback($submit);
        $client->method('inspect')->willReturnCallback(static function () use ($commands, $answer): array {
            [$command] = array_last($commands->getArrayCopy()) ?? [[]];
            $error = $answer($command);

            return ['state' => 'exited', 'exitCode' => $error === null ? 0 : -1, 'stdout' => '', 'stderr' => '', 'error' => $error];
        });
        $client->method('release')->willReturn(true);
        ProcessExecutor::configureNativeExecution($client);

        return $commands;
    }

    /** @param list<string> $arguments */
    private function encode(array $arguments): void
    {
        $result = ProcessExecutor::exec(['/usr/bin/ffmpeg', '-v', 'error', '-y', ...$arguments], 30);
        self::assertSame(0, $result['code'], $result['error']);
    }
}
