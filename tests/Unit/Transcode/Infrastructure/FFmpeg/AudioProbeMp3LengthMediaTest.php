<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transcode\Infrastructure\FFmpeg;

use App\Transcode\Infrastructure\FFmpeg\FFprobeAdapter;
use Baander\MediaMetadata\Tests\Support\SpokenAudioFiles;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Serializer\Encoder\JsonEncoder;

final class AudioProbeMp3LengthMediaTest extends TestCase
{
    private string $folder;
    private string $samples;

    protected function setUp(): void
    {
        $this->folder = sys_get_temp_dir() . '/baander-mp3-length-' . (random_bytes(6) |> bin2hex(...));
        mkdir($this->folder, 0700);
        $this->samples = dirname(__DIR__, 5) . '/packages/baander-media-metadata/tests/Fixtures/spoken-audio';
        // Notes each call and passes it on.
        $ffprobe = new ExecutableFinder()->find('ffprobe');
        file_put_contents($this->folder . '/ffprobe', "#!/bin/sh\necho call >> '{$this->folder}/calls'\nexec $ffprobe \"\$@\"\n");
        chmod($this->folder . '/ffprobe', 0700);
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->folder);
    }

    /** @return iterable<string, array{int, float}> */
    public static function lengths(): iterable
    {
        yield 'two minutes' => [10, 120.48];
        yield 'an hour' => [300, 3614.4];
    }

    #[DataProvider('lengths')]
    public function testAnMp3WithoutALengthHeaderHasTheLengthOfItsPackets(int $times, float $length): void
    {
        $stream = str_repeat((string) file_get_contents($this->samples . '/no-length.mp3'), $times);
        file_put_contents($this->folder . '/book.mp3', $stream);
        self::assertSame($length, SpokenAudioFiles::mp3Length($stream));

        $probe = $this->adapter()->probeAudio($this->folder . '/book.mp3');

        self::assertSame($length, $probe->length());
        self::assertSame(2, $this->calls());
    }

    /** Counting reads the whole file, so a file that states its length is probed once. */
    public function testAnMp3WithALengthHeaderIsReadOnce(): void
    {
        $probe = $this->adapter()->probeAudio($this->samples . '/id3-chapters.mp3');

        self::assertSame(12.0, $probe->length());
        self::assertSame(1, $this->calls());
    }

    /** A list of them would pass the bounded output of the probe, and the import then calls the file damaged. */
    public function testAFileWithThousandsOfChaptersIsProbed(): void
    {
        $frames = '';
        for ($index = 0; $index < 10_000; ++$index) {
            $id = "c{$index}\0";
            $frames .= 'CHAP' . pack('Nn', strlen($id) + 16, 0) . $id . pack('N4', $index, $index + 1, 0xFFFFFFFF, 0xFFFFFFFF);
        }
        $size = strlen($frames);
        $tag = "ID3\x03\0\0" . pack('C4', $size >> 21 & 127, $size >> 14 & 127, $size >> 7 & 127, $size & 127) . $frames;
        file_put_contents($this->folder . '/book.mp3', $tag . file_get_contents($this->samples . '/no-length.mp3'));

        self::assertEqualsWithDelta(12.0, $this->adapter()->probeAudio($this->folder . '/book.mp3')->length(), 0.1);
    }

    private function adapter(): FFprobeAdapter
    {
        return new FFprobeAdapter(new JsonEncoder(), $this->folder . '/ffprobe');
    }

    private function calls(): int
    {
        return substr_count((string) file_get_contents($this->folder . '/calls'), 'call');
    }
}
