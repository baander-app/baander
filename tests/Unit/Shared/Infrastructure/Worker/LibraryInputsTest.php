<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Infrastructure\Worker;

use App\Shared\Infrastructure\Worker\LibraryInputs;
use App\Shared\Infrastructure\Worker\NativeMediaCommand;
use App\Transcode\Infrastructure\FFmpeg\FFmpegArguments;
use App\Transcode\Infrastructure\FFmpeg\FFmpegInputKind;
use App\Transcode\Infrastructure\FFmpeg\ProcessExecutor;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

/** The step that opens the library files of a real FFmpeg or ffprobe command before it runs. */
final class LibraryInputsTest extends TestCase
{
    private string $directory;
    private string $song;
    private string $film;

    protected function setUp(): void
    {
        $this->directory = realpath(sys_get_temp_dir()) . '/baander-library-inputs-' . bin2hex(random_bytes(8));
        mkdir($this->directory . '/library', 0700, true);
        mkdir($this->directory . '/other library', 0700);
        $this->song = $this->directory . '/library/song.mp3';
        $this->film = $this->directory . '/library/Fílm $1 & "two" %03d.mkv';
        self::ffmpeg('-f', 'lavfi', '-i', 'sine=duration=2', $this->song);
        self::ffmpeg('-f', 'lavfi', '-i', 'testsrc=duration=2:size=64x64:rate=5', '-f', 'lavfi', '-i', 'sine=duration=2', $this->film);
        self::ffmpeg('-f', 'lavfi', '-i', 'sine=duration=5', $this->directory . '/other library/private.mp3');
        file_put_contents($this->directory . '/access-token.secret', str_repeat('secret-0123456789', 40));
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->directory);
    }

    public function testALibraryFileIsReadThroughItsDescriptor(): void
    {
        self::assertSame('mp3|2.0', $this->probe($this->song, FFmpegInputKind::LibraryAudio));
        self::assertSame('matroska,webm|2.0', $this->probe($this->film, FFmpegInputKind::LibraryVideo));
    }

    public function testBothInputsOfOneFileReadItOnTheirOwn(): void
    {
        $output = $this->directory . '/out.mkv';
        $result = ProcessExecutor::exec(['/usr/bin/ffmpeg', '-nostdin', '-v', 'error',
            ...FFmpegArguments::inputClause($this->film, FFmpegInputKind::LibraryVideo),
            '-ss', '1', ...FFmpegArguments::inputClause($this->film, FFmpegInputKind::LibraryVideo),
            '-map', '0:v', '-map', '1:a', '-c', 'copy', $output]);

        self::assertSame(['', 0], [$result['error'], $result['code']]);
        self::assertSame('2', self::entry('format=nb_streams', $output));
    }

    /** @param string $target what the song's name leads to when the command starts */
    #[DataProvider('swaps')]
    public function testAFileSwappedAfterItWasResolvedIsNotOpened(string $target): void
    {
        unlink($this->song);
        $target === '' ? posix_mkfifo($this->song, 0600) : symlink($target, $this->song);
        $output = $this->directory . '/out.wav';
        $startedAt = hrtime(true);

        $result = ProcessExecutor::exec(['/usr/bin/ffmpeg', '-nostdin', '-v', 'error',
            ...FFmpegArguments::inputClause($this->song, FFmpegInputKind::LibraryAudio), $output], 10);

        self::assertSame(1, $result['code']);
        self::assertSame('The media source is missing, or no longer the file that was resolved: ' . $this->song, trim($result['error']));
        self::assertFileDoesNotExist($output);
        self::assertLessThan(5_000_000_000, hrtime(true) - $startedAt);
    }

    /** @return iterable<string, array{string}> */
    public static function swaps(): iterable
    {
        yield 'a song of another library' => ['../other library/private.mp3'];
        yield 'a secret of the server' => ['../access-token.secret'];
        yield 'a FIFO' => [''];
    }

    /**
     * What FFmpeg made of a secret if it did open one: the whitelist refuses it, also when its name
     * has the extension of a format that is known by its frames alone.
     */
    #[DataProvider('secretNames')]
    public function testTheFormatWhitelistLetsNothingOfATextFileOut(string $name, FFmpegInputKind $kind): void
    {
        $name = $this->directory . '/' . $name;
        copy($this->directory . '/access-token.secret', $name);
        foreach ([['-c', 'copy', '-f', 'matroska'], ['-f', 'wav']] as $format) {
            $output = $this->directory . '/leak';
            $command = ['/usr/bin/ffmpeg', '-nostdin', '-y', '-v', 'verbose', ...FFmpegArguments::inputClause($name, $kind), ...$format, $output];
            $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            self::assertIsResource($process);
            $text = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);

            self::assertNotSame(0, proc_close($process));
            self::assertStringNotContainsString('0123456789', $text);
            self::assertStringNotContainsString('0123456789', (string) @file_get_contents($output));
        }
    }

    /** @return iterable<string, array{string, FFmpegInputKind}> */
    public static function secretNames(): iterable
    {
        foreach (['mp3', 'aac', 'flac', 'ogg', 'wav', 'm4a', 'wma', 'aiff'] as $extension) {
            yield $extension => ['leak.' . $extension, FFmpegInputKind::LibraryAudio];
        }
        foreach (['mp4', 'mkv', 'avi', 'wmv'] as $extension) {
            yield $extension => ['leak.' . $extension, FFmpegInputKind::LibraryVideo];
        }
    }

    public function testOnlyLibraryInputsNeedTheStep(): void
    {
        foreach ([
            ['/usr/bin/ffmpeg', '-version'],
            ['/usr/bin/ffmpeg', ...FFmpegArguments::inputClause('/cache/chunk.mp4', FFmpegInputKind::DownloadChunk), '/cache/out.mp4'],
            ['/usr/bin/ffmpeg', ...FFmpegArguments::inputClause('sine=duration=1', FFmpegInputKind::GeneratedSource), '/cache/out.mp4'],
            [NativeMediaCommand::CONFINEMENT_LAUNCHER, 'confine', '--read', '/media/Heat', '--', '/usr/bin/ffprobe',
                '-format_whitelist', 'dvdvideo,mpeg', '-protocol_whitelist', 'file', '-f', 'dvdvideo', '-i', '/media/Heat'],
        ] as $command) {
            self::assertSame($command, LibraryInputs::hold($command));
        }

        $command = ['/usr/bin/ffmpeg', ...FFmpegArguments::inputClause('/media/a.mkv', FFmpegInputKind::LibraryVideo),
            ...FFmpegArguments::inputClause('/media/b.mkv', FFmpegInputKind::LibraryVideo),
            ...FFmpegArguments::inputClause('/media/a.mkv', FFmpegInputKind::LibraryVideo)];
        $held = LibraryInputs::hold($command);
        $step = array_search(dirname(__DIR__, 5) . '/bin/open-media-input.php', $held, true);
        self::assertIsInt($step);
        self::assertSame(['/media/a.mkv', '/media/b.mkv', '--', ...$command], array_slice($held, $step + 1));
    }

    private function probe(string $path, FFmpegInputKind $kind): string
    {
        $result = ProcessExecutor::exec(['/usr/bin/ffprobe', '-v', 'error', '-of', 'default=nk=1:nw=1',
            '-show_entries', 'format=format_name,duration', ...FFmpegArguments::inputClause($path, $kind)]);
        self::assertSame(['', 0], [$result['error'], $result['code']]);
        [$format, $duration] = explode("\n", trim($result['output']));

        return sprintf('%s|%.1f', $format, round((float) $duration, 1));
    }

    private static function entry(string $entry, string $path): string
    {
        return trim(ProcessExecutor::exec(['/usr/bin/ffprobe', '-v', 'error', '-of', 'default=nk=1:nw=1', '-show_entries', $entry, '-i', $path])['output']);
    }

    private static function ffmpeg(string ...$arguments): void
    {
        $result = ProcessExecutor::exec(['/usr/bin/ffmpeg', '-nostdin', '-v', 'error', ...array_values($arguments)]);
        self::assertSame(0, $result['code'], $result['error']);
    }
}
