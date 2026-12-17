<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transcode\Infrastructure\FFmpeg;

use App\Shared\Domain\ValueObject\DiscFormat;
use App\Shared\Domain\ValueObject\DiscTitle;
use App\Transcode\Application\DTO\MediaTrack;
use App\Transcode\Domain\ValueObject\PresentationSelection;
use App\Transcode\Infrastructure\FFmpeg\CopySegmentArguments;
use App\Transcode\Infrastructure\FFmpeg\VideoSourceInput;
use App\Transcode\Infrastructure\Packaging\PublishedPresentationReader;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

/**
 * A Blu-ray title copied for a destination that passes its audio through publishes that audio as the
 * title carries it. The source is an MPEG-TS clip of the kind a Blu-ray playlist plays, H.264 with
 * 5.1 audio on a clock past zero, read as a file where the copy reads the `bluray:` input: the same
 * MPEG-TS demuxer names the streams, and their stream-type codec tags, either way.
 */
final class CopyAudioPassthroughMediaTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/baander-audio-passthrough-' . bin2hex(random_bytes(6));
        mkdir($this->directory);
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->directory);
    }

    /** @return iterable<string, array{list<string>, string, string}> */
    public static function passedThroughAudio(): iterable
    {
        yield 'TrueHD' => [['-c:a', 'truehd', '-strict', 'experimental'], 'truehd', 'mlpa'];
        yield 'DTS' => [['-c:a', 'dca', '-strict', 'experimental'], 'dts', 'mp4a.a9'];
        yield 'E-AC-3' => [['-c:a', 'eac3'], 'eac3', 'ec-3'];
        yield 'AC-3' => [['-c:a', 'ac3'], 'ac3', 'ac-3'];
    }

    /**
     * @param list<string> $encoder the FFmpeg options that encode the clip's audio
     * @param string $codec the audio's FFmpeg codec name
     * @param string $codecs the RFC 6381 name the published presentation gives it
     */
    #[DataProvider('passedThroughAudio')]
    public function testTheCopyPublishesTheTitlesAudioAsTheTitleCarriesIt(array $encoder, string $codec, string $codecs): void
    {
        $clip = $this->directory . '/00001.m2ts';
        $this->runMedia(['/usr/bin/ffmpeg', '-hide_banner', '-loglevel', 'error', '-y',
            '-f', 'lavfi', '-i', 'testsrc2=s=128x72:r=24000/1001', '-f', 'lavfi', '-i', 'sine=frequency=440:sample_rate=48000',
            '-filter_complex', '[1:a]pan=5.1|c0=c0|c1=c0|c2=c0|c3=c0|c4=c0|c5=c0[audio]', '-map', '0:v', '-map', '[audio]', '-t', '8',
            '-c:v', 'libx264', '-threads', '1', '-g', '24', '-keyint_min', '24', '-sc_threshold', '0', '-pix_fmt', 'yuv420p',
            ...$encoder, '-output_ts_offset', '600', '-f', 'mpegts', '-mpegts_m2ts_mode', '1', $clip]);
        $boundary = (float) trim($this->runMedia(['/usr/bin/ffprobe', '-v', 'error', '-select_streams', 'v:0',
            '-show_entries', 'stream=start_time', '-of', 'csv=p=0', $clip]));
        $output = $this->directory . '/presentation';
        mkdir($output);

        $this->runMedia(self::readingTheClip(new CopySegmentArguments()->build(
            VideoSourceInput::disc($this->directory, new DiscTitle(DiscFormat::Bluray, 1)),
            new PresentationSelection('copy', 'source-hash', 0, 1, 'mp4', audioPassthrough: true),
            $output,
            $boundary,
            'h264',
            audioCodec: $codec,
        ), $this->directory, $clip));

        $presentation = new PublishedPresentationReader()->read($output);
        self::assertNotNull($presentation, 'The published presentation is readable.');
        self::assertTrue($presentation->complete);
        $audio = $presentation->track(MediaTrack::Audio);
        self::assertNotNull($audio);
        self::assertSame($codecs, $audio->codec);
        $joined = $output . '/audio.mp4';
        file_put_contents($joined, file_get_contents($output . '/' . $audio->initFile));
        foreach ($audio->segments as $segment) {
            file_put_contents($joined, file_get_contents($output . '/' . $segment->file), FILE_APPEND);
        }
        $streams = json_decode($this->runMedia(['/usr/bin/ffprobe', '-v', 'error', '-show_entries', 'stream=codec_name,channels', '-of', 'json', $joined]), true, 8, JSON_THROW_ON_ERROR)['streams'];
        self::assertSame([[$codec, 6]], array_map(static fn(array $stream): array => [$stream['codec_name'], $stream['channels']], $streams));
    }

    /**
     * The copy's command with the clip as its input in place of the title's playlist.
     *
     * @param list<string> $arguments
     * @return list<string>
     */
    private static function readingTheClip(array $arguments, string $backup, string $clip): array
    {
        $input = array_search('bluray:' . $backup, $arguments, true);
        self::assertIsInt($input);
        self::assertSame(['-playlist', '1', '-i'], array_slice($arguments, $input - 3, 3));
        array_splice($arguments, $input - 3, 4, ['-i', $clip]);

        return $arguments;
    }

    /** @param list<string> $command */
    private function runMedia(array $command): string
    {
        $process = new Process($command);
        $process->setTimeout(120);
        $process->mustRun();

        return $process->getOutput();
    }
}
