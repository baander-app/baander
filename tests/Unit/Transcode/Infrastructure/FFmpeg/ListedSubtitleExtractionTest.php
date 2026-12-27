<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transcode\Infrastructure\FFmpeg;

use App\Transcode\Infrastructure\FFmpeg\FFmpegArguments;
use App\Transcode\Infrastructure\FFmpeg\ListedSubtitleExtraction;
use App\Transcode\Infrastructure\FFmpeg\ProcessExecutor;
use App\Transcode\Infrastructure\FFmpeg\VideoSourceInput;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ListedSubtitleExtractionTest extends TestCase
{
    private const string QUALIFICATION = 'tests/Fixtures/Transcode/Subtitles/media/qualification.mkv';

    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/baander-listed-' . bin2hex(random_bytes(6));
        mkdir($this->directory);
    }

    protected function tearDown(): void
    {
        array_map(unlink(...), glob($this->directory . '/*') ?: []);
        rmdir($this->directory);
    }

    /** @return iterable<string, array{int, string, float, float}> stream, format, when the film starts, and the time the subtitles count from */
    public static function streams(): iterable
    {
        yield 'SubRip' => [2, 'vtt', 0.0, 0.0];
        yield 'a styled script' => [3, 'ass', 0.0, 0.0];
        yield 'an older styled script' => [4, 'ass', 0.0, 0.0];
        yield 'WebVTT' => [5, 'vtt', 0.0, 0.0];
        yield 'a film that starts later, from its start' => [2, 'vtt', 5.0, 5.0];
        yield 'a film that starts later, from zero' => [3, 'ass', 5.0, 0.0];
        yield 'from shortly before zero, as a film with an encoder delay' => [2, 'vtt', 0.0, -0.007];
    }

    #[DataProvider('streams')]
    public function testATextStreamIsTheSameAsFromTheWholeFilm(int $stream, string $format, float $filmStart, float $origin): void
    {
        $film = $filmStart === 0.0 ? self::qualification() : $this->film($filmStart);
        $whole = $this->directory . '/whole';
        $listed = $this->directory . '/listed';
        $output = ['streamIndex' => $stream, 'format' => $format];
        self::succeed(FFmpegArguments::subtitleAssetsExtraction(VideoSourceInput::file($film), [[...$output, 'path' => $whole]], $origin));

        self::assertTrue(self::extract($film, [[...$output, 'path' => $listed]], $origin));

        self::assertFileEquals($whole, $listed);
        self::assertSame([$listed, $whole], glob($this->directory . '/{listed,whole}*', GLOB_BRACE));
    }

    public function testAnImageStreamKeepsItsPackets(): void
    {
        $images = $this->directory . '/images';
        $packets = static fn (string $path, string $stream): string => (string) preg_replace(
            '/^#.*\R/m',
            '',
            self::succeed(['/usr/bin/ffmpeg', '-nostdin', '-loglevel', 'error', '-copyts', '-i', $path, '-map', $stream, '-c', 'copy', '-f', 'framemd5', '-']),
        );

        self::assertTrue(self::extract(self::qualification(), [['streamIndex' => 6, 'format' => 'copy', 'path' => $images]]));

        self::assertSame($packets(self::qualification(), '0:6'), $packets($images, '0:0'));
        self::assertNotSame('', $packets($images, '0:0'));
    }

    public function testAFilmWithBlocksBeforeZeroIsReadWhole(): void
    {
        $output = $this->directory . '/listed';

        self::assertFalse(self::extract($this->film(-2.0), [['streamIndex' => 2, 'format' => 'vtt', 'path' => $output]]));
        self::assertFileDoesNotExist($output);
    }

    /** A killed run leaves its excerpt, and outputs that hold a part of their cues. */
    public function testWhatAnEarlierRunLeftIsNotTakenForAnOutput(): void
    {
        $film = $this->directory . '/film.mkv';
        // The index no longer names the track of stream 3.
        file_put_contents($film, str_replace("\xF7\x81\x04", "\xF7\x81\x6F", (string) file_get_contents(self::qualification()), $changed));
        self::assertGreaterThan(0, $changed);
        $listed = $this->directory . '/listed';
        $unlisted = $this->directory . '/unlisted';
        foreach ([$listed . '.input', $listed, $unlisted] as $left) {
            file_put_contents($left, "\nDialogue: left");
        }

        self::assertFalse(self::extract($film, [['streamIndex' => 2, 'format' => 'vtt', 'path' => $listed], ['streamIndex' => 3, 'format' => 'ass', 'path' => $unlisted]]));

        self::assertStringContainsString('NATIVE MARK 1', (string) file_get_contents($listed));
        self::assertFileDoesNotExist($unlisted);
        self::assertFileDoesNotExist($listed . '.input');
    }

    public function testNothingIsLeftWhenTheReadingIsStopped(): void
    {
        $output = $this->directory . '/listed';

        self::assertFalse(self::extract(self::qualification(), [['streamIndex' => 2, 'format' => 'vtt', 'path' => $output]], continue: false));
        self::assertSame([], glob($this->directory . '/*'));
    }

    /** @param list<array{streamIndex: int, format: string, path: string}> $outputs */
    private static function extract(string $film, array $outputs, float $origin = 0.0, bool $continue = true): bool
    {
        return ListedSubtitleExtraction::extract($film, $outputs, $origin, '/usr/bin/ffmpeg', 30, static fn (): bool => $continue);
    }

    /** The qualification film with its streams moved in time. */
    private function film(float $start): string
    {
        $path = $this->directory . '/film.mkv';
        self::succeed(['/usr/bin/ffmpeg', '-nostdin', '-loglevel', 'error', '-i', self::qualification(), '-map', '0', '-c', 'copy', '-avoid_negative_ts', 'disabled', '-output_ts_offset', (string) $start, $path]);

        return $path;
    }

    /** @param list<string> $command */
    private static function succeed(array $command): string
    {
        $result = ProcessExecutor::exec($command);
        self::assertSame(0, $result['code'], $result['error']);

        return $result['output'];
    }

    /** The film's real path, as a library resolves it. */
    private static function qualification(): string
    {
        return dirname(__DIR__, 5) . '/' . self::QUALIFICATION;
    }
}
