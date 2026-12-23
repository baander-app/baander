<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transcode\Infrastructure\FFmpeg\Download;

use App\Transcode\Domain\ValueObject\AacImplementation;
use App\Transcode\Infrastructure\FFmpeg\Download\DownloadAudioCommand;
use App\Transcode\Infrastructure\FFmpeg\Download\MuxTrack;
use App\Transcode\Infrastructure\FFmpeg\Download\OfflineMuxer;
use App\Transcode\Infrastructure\FFmpeg\FFmpegArguments;
use App\Transcode\Infrastructure\FFmpeg\ProcessExecutor;
use App\Transcode\Infrastructure\FFmpeg\VideoSourceInput;
use PHPUnit\Framework\TestCase;

/**
 * Joins a download of a generated title with three audio tracks, two text subtitle tracks, chapters
 * and a poster, and reads back what the MP4 carries.
 */
final class DownloadMuxMediaTest extends TestCase
{
    use DownloadMedia;

    private const float DURATION = 2.0;

    public function testTheFileCarriesItsTracksChaptersTagsAndCoverWithTheIndexFirst(): void
    {
        $source = $this->source();
        $video = $this->video($source, 'libx265');
        $manifest = $this->encode($video);
        $input = VideoSourceInput::file($source);
        $audio = new DownloadAudioCommand(aacImplementation: AacImplementation::Bac);
        $commands = [];
        $tracks = [];
        foreach ($video->probe->audioStreams as $ordinal => $track) {
            $path = sprintf('%s/audio-%d.mp4', $this->work, $ordinal);
            $commands[] = $audio->build($input, $track, $ordinal, $ordinal === 0, $manifest->plan->start(), self::DURATION, $path);
            self::assertSame(0, ProcessExecutor::exec(end($commands), 300)['code']);
            $tracks[] = new MuxTrack($path, $track->language, $track->title);
        }
        $subtitles = [];
        foreach ($video->probe->subtitleStreams as $ordinal => $subtitle) {
            $path = sprintf('%s/subtitle-%d.vtt', $this->work, $ordinal);
            $extraction = FFmpegArguments::subtitleAssetExtraction($source, $subtitle->index, $path, 'vtt', $subtitle->codec, false);
            self::assertSame(0, ProcessExecutor::exec($extraction, 300)['code']);
            $subtitles[] = new MuxTrack($path, $subtitle->language, $subtitle->title, $ordinal === 1);
        }
        $cover = $this->work . '/cover.png';
        self::ffmpeg(['-f', 'lavfi', '-i', 'testsrc2=s=200x300', '-frames:v', '1', $cover]);
        $output = $this->work . '/Heat.mp4';
        $tags = ['title' => 'Heat', 'date' => '1995', 'show' => 'Crime Stories', 'season_number' => '1', 'episode_sort' => '2', 'episode_id' => 'S01E02'];

        new OfflineMuxer()->join($manifest, 'hevc', $tracks, $subtitles, $video->probe->chapters, $tags, $cover, $output);

        self::assertContains('copy', $commands[0], 'The AAC track the device plays is copied.');
        self::assertNotContains('copy', $commands[1]);
        $file = self::probe($output);
        $streams = array_map(static fn (array $stream): array => [
            $stream['codec_type'],
            $stream['codec_name'],
            $stream['codec_tag_string'],
            $stream['channel_layout'] ?? null,
            $stream['tags']['language'] ?? null,
            $stream['disposition']['default'],
            $stream['disposition']['attached_pic'],
        ], $file['streams']);
        self::assertSame([
            ['video', 'hevc', 'hvc1', null, 'und', 1, 0],
            ['audio', 'aac', 'mp4a', 'stereo', 'eng', 1, 0],
            ['audio', 'aac', 'mp4a', '5.1', 'dan', 0, 0],
            ['audio', 'aac', 'mp4a', '5.1', 'deu', 0, 0],
            ['subtitle', 'mov_text', 'tx3g', null, 'eng', 0, 0],
            ['subtitle', 'mov_text', 'tx3g', null, 'dan', 1, 0],
            // The QuickTime chapter track, which Apple's players read the chapters from.
            ['data', 'bin_data', 'text', null, 'eng', 0, 0],
            ['video', 'png', '[0][0][0][0]', null, null, 0, 1],
        ], $streams);
        self::assertSame(['Opening', 'Heist'], array_map(static fn (array $chapter): string => $chapter['tags']['title'], $file['chapters']));
        self::assertEqualsWithDelta(1.0, (float) $file['chapters'][1]['start_time'], 0.001);
        self::assertEquals($tags, array_intersect_key($file['format']['tags'], $tags));
        $boxes = self::topLevelBoxes($output);
        self::assertLessThan(array_search('mdat', $boxes, true), array_search('moov', $boxes, true), 'The index precedes the media: ' . implode(', ', $boxes));
    }

    public function testAWebpPosterIsCarriedAsJpegCoverArt(): void
    {
        $source = $this->work . '/plain.mkv';
        self::ffmpeg(['-f', 'lavfi', '-i', 'testsrc2=s=320x180:r=25:d=1', '-c:v', 'libx264', '-pix_fmt', 'yuv420p', $source]);
        $manifest = $this->encode($this->video($source, 'libx264'));
        $cover = $this->work . '/cover.webp';
        self::ffmpeg(['-f', 'lavfi', '-i', 'testsrc2=s=200x300', '-frames:v', '1', '-c:v', 'libwebp', $cover]);
        $output = $this->work . '/download.mp4';

        new OfflineMuxer()->join($manifest, 'h264', [], [], [], [], $cover, $output);

        $streams = array_map(
            static fn (array $stream): array => [$stream['codec_name'], $stream['disposition']['attached_pic']],
            self::probe($output)['streams'],
        );
        self::assertSame([['h264', 0], ['mjpeg', 1]], $streams);
    }

    /** @return list<string> the types of the file's top-level boxes, in order */
    private static function topLevelBoxes(string $path): array
    {
        $handle = fopen($path, 'rb');
        self::assertIsResource($handle);
        $boxes = [];
        $offset = 0;
        $size = filesize($path);
        while ($offset + 8 <= $size) {
            fseek($handle, $offset);
            $header = unpack('Nsize/a4type', (string) fread($handle, 8));
            self::assertIsArray($header);
            $length = $header['size'] === 1 ? unpack('J', (string) fread($handle, 8))[1] : $header['size'];
            $boxes[] = $header['type'];
            $offset += max(8, $length);
        }
        fclose($handle);

        return $boxes;
    }

    /**
     * Two seconds of video with an AAC stereo, an AC-3 5.1 and a FLAC 7.1 track, an SRT and an ASS
     * subtitle track and two chapters.
     */
    private function source(): string
    {
        $srt = $this->work . '/source.en.srt';
        $ass = $this->work . '/source.da.ass';
        $chapters = $this->work . '/source.ffmeta';
        file_put_contents($srt, "1\n00:00:00,200 --> 00:00:01,500\nThe first line.\n");
        file_put_contents($ass, "[Script Info]\nScriptType: v4.00+\n\n[V4+ Styles]\nFormat: Name, Fontname, Fontsize, PrimaryColour, SecondaryColour, OutlineColour, BackColour, Bold, Italic, Underline, StrikeOut, ScaleX, ScaleY, Spacing, Angle, BorderStyle, Outline, Shadow, Alignment, MarginL, MarginR, MarginV, Encoding\nStyle: Default,Arial,20,&H00FFFFFF,&H000000FF,&H00000000,&H00000000,0,0,0,0,100,100,0,0,1,1,0,2,10,10,10,1\n\n[Events]\nFormat: Layer, Start, End, Style, Name, MarginL, MarginR, MarginV, Effect, Text\nDialogue: 0,0:00:00.50,0:00:01.80,Default,,0,0,0,,Den første linje.\n");
        file_put_contents($chapters, ";FFMETADATA1\n[CHAPTER]\nTIMEBASE=1/1000\nSTART=0\nEND=1000\ntitle=Opening\n[CHAPTER]\nTIMEBASE=1/1000\nSTART=1000\nEND=2000\ntitle=Heist\n");
        $path = $this->work . '/source.mkv';
        $duration = (string) self::DURATION;
        self::ffmpeg([
            '-f', 'lavfi', '-i', 'testsrc2=s=320x180:r=25:d=' . $duration,
            '-f', 'lavfi', '-i', 'sine=frequency=440:sample_rate=48000:duration=' . $duration,
            '-f', 'lavfi', '-i', 'sine=frequency=330:sample_rate=48000:duration=' . $duration,
            '-f', 'lavfi', '-i', 'sine=frequency=550:sample_rate=48000:duration=' . $duration,
            '-i', $srt, '-i', $ass, '-i', $chapters,
            '-map', '0:v', '-map', '1:a', '-map', '2:a', '-map', '3:a', '-map', '4:s', '-map', '5:s', '-map_chapters', '6',
            '-c:v', 'libx264', '-pix_fmt', 'yuv420p',
            '-c:a:0', 'aac', '-ac:a:0', '2',
            '-c:a:1', 'ac3', '-ac:a:1', '6',
            '-c:a:2', 'flac', '-ac:a:2', '8',
            '-c:s:0', 'srt', '-c:s:1', 'ass',
            '-metadata:s:a:0', 'language=eng', '-metadata:s:a:1', 'language=dan', '-metadata:s:a:2', 'language=deu',
            '-metadata:s:s:0', 'language=eng', '-metadata:s:s:1', 'language=dan',
            $path,
        ]);

        return $path;
    }
}
