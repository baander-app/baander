<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transcode\Infrastructure\FFmpeg\Download;

use App\Catalog\Application\Dto\VideoSubtitleAsset;
use App\Catalog\Application\Port\VideoSubtitleInventoryPort;
use App\Catalog\Domain\Model\Video;
use App\Library\Application\Port\LibraryMediaFilesInterface;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use App\Transcode\Application\DTO\DownloadRateMode;
use App\Transcode\Application\DTO\LibplaceboDevice;
use App\Transcode\Application\DTO\OfflineEncodeError;
use App\Transcode\Infrastructure\FFmpeg\Download\ChunkManifest;
use App\Transcode\Infrastructure\FFmpeg\Download\ChunkPlanner;
use App\Transcode\Infrastructure\FFmpeg\ProcessExecutor;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Whole downloads with subtitles, as tracks and drawn into the picture. The qualification fixture's
 * subtitles show stairs at 1-3 s and 5-7 s at (64, 54) of 640x360: a picture 32, 64 and 96 wide in steps of
 * 16 lines, or a glyph 18, 36 and 54 wide in steps of 18.
 */
final class DownloadSubtitleMediaTest extends TestCase
{
    use DownloadMedia {
        tearDown as private removeWork;
    }

    private const string FIXTURES = __DIR__ . '/../../../../../Fixtures/Transcode/Subtitles/media';

    private const int VIDEO_START = 4;

    /** The fixture's subtitle streams in the sources made here, by the key the catalog gives them. */
    private const array STREAMS = ['ass' => 1, 'hdmv_pgs_subtitle' => 2, 'dvd_subtitle' => 3];

    private const int FONT_STREAM = 4;

    protected function tearDown(): void
    {
        ProcessExecutor::configureNativeExecution(null);
        $this->removeWork();
    }

    /** @return iterable<string, array{bool}> */
    public static function starts(): iterable
    {
        yield 'a container that starts with its video' => [false];
        yield 'audio before the video' => [true];
    }

    #[DataProvider('starts')]
    public function testTextSubtitlesBecomeTracksOnTheVideosTimeline(bool $audioFirst): void
    {
        $srt = $this->work . '/embedded.srt';
        // The video lasts from 4 s to 10 s: a cue it starts in, two that overlap, one it ends in and one after it.
        file_put_contents($srt, "1\n00:00:03,000 --> 00:00:05,000\nBefore\n\n2\n00:00:06,000 --> 00:00:08,000\nFirst voice\n\n3\n00:00:07,000 --> 00:00:09,000\n<i>Second</i> voice\n\n4\n00:00:09,500 --> 00:00:12,000\nLast\n\n5\n00:00:13,000 --> 00:00:14,000\nAfter\n");
        $source = $this->work . '/source.mkv';
        self::ffmpeg([
            '-itsoffset', (string) self::VIDEO_START, '-f', 'lavfi', '-i', 'testsrc2=s=320x180:r=24:d=6',
            ...($audioFirst ? ['-f', 'lavfi', '-i', 'sine=d=10'] : ['-itsoffset', (string) self::VIDEO_START, '-f', 'lavfi', '-i', 'sine=d=6']),
            '-i', $srt, '-itsoffset', '2', '-i', self::FIXTURES . '/qualification.en.sdh.ass',
            '-map', '0', '-map', '1', '-map', '2', '-map', '3', '-c:v', 'libx264', '-pix_fmt', 'yuv420p', '-c:a', 'aac', '-c:s:0', 'srt', '-c:s:1', 'copy', $source,
        ]);
        $sidecar = $this->work . '/source.de.srt';
        // Players count a file's cues from where the container starts.
        file_put_contents($sidecar, sprintf("1\n00:00:%1\$02d,000 --> 00:00:%2\$02d,000\nGrüße\n", $audioFirst ? 5 : 1, $audioFirst ? 6 : 2));
        $video = Video::create($source, 'content');
        $inventory = $this->inventory($video, $source, [
            'srt' => ['asset' => ['codec' => 'subrip', 'sourceKind' => 'embedded', 'streamIndex' => 2], 'row' => ['language' => 'en', 'title' => 'English']],
            'ass' => ['asset' => ['codec' => 'ass', 'sourceKind' => 'embedded', 'streamIndex' => 3], 'row' => ['language' => 'dan', 'title' => 'Dansk (for hørehæmmede)', 'isSdh' => true]],
            'side' => ['asset' => ['codec' => 'subrip', 'sourceKind' => 'sidecar', 'libraryId' => new Uuid(), 'resolvedPath' => $sidecar, 'sidecarContentDigest' => hash_file('xxh3', $sidecar)], 'row' => ['language' => 'de', 'title' => 'Deutsch', 'isForced' => true]],
        ]);
        $request = $this->encodeRequest($video, $source, ['audioStreams' => [1], 'subtitles' => ['side', 'srt', 'ass']]);

        $this->offlineEncode($video, $source, $inventory, $this->files())->encode($request, $this->monitor(), self::softwareEncoders());

        $tracks = array_values(array_filter(self::probe($request->output)['streams'], static fn (array $stream): bool => $stream['codec_type'] === 'subtitle'));
        self::assertSame([
            ['mov_text', 'deu', 'Deutsch', 1, 1, 0],
            ['mov_text', 'eng', 'English', 0, 0, 0],
            ['mov_text', 'dan', 'Dansk (for hørehæmmede)', 0, 0, 1],
        ], array_map(static fn (array $stream): array => [
            $stream['codec_name'], $stream['tags']['language'], $stream['tags']['name'],
            $stream['disposition']['default'], $stream['disposition']['forced'], $stream['disposition']['hearing_impaired'],
        ], $tracks));
        self::assertSame(["00:00:01,000 --> 00:00:02,000\nGrüße"], $this->cues($request->output, 0));
        self::assertSame([
            "00:00:00,000 --> 00:00:01,000\nBefore",
            "00:00:02,000 --> 00:00:03,000\nFirst voice",
            "00:00:03,000 --> 00:00:04,000\nFirst voice\n<i>Second</i> voice",
            "00:00:04,000 --> 00:00:05,000\n<i>Second</i> voice",
            "00:00:05,500 --> 00:00:06,000\nLast",
        ], $this->cues($request->output, 1));
        self::assertSame(["00:00:00,000 --> 00:00:01,000\n\u{E000}", "00:00:03,000 --> 00:00:05,000\n\u{E000}"], $this->cues($request->output, 2));
    }

    public function testATrackWithoutACueInsideTheVideoIsCarriedEmpty(): void
    {
        [$video, $source] = $this->source();
        $sidecar = $this->work . '/late.vtt';
        file_put_contents($sidecar, "WEBVTT\n\n01:00:00.000 --> 01:00:02.000\nLate\n");
        $inventory = $this->inventory($video, $source, ['late' => ['asset' => ['codec' => 'webvtt', 'sourceKind' => 'sidecar', 'libraryId' => new Uuid(), 'resolvedPath' => $sidecar], 'row' => []]]);
        $request = $this->encodeRequest($video, $source, ['subtitles' => ['late']]);

        $this->offlineEncode($video, $source, $inventory, $this->files())->encode($request, $this->monitor(), self::softwareEncoders());

        self::assertSame(['h264', 'mov_text'], array_column(self::probe($request->output)['streams'], 'codec_name'));
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function lostSubtitles(): iterable
    {
        yield 'a track that is gone' => [['subtitles' => ['gone']]];
        yield 'a track that is an image now' => [['subtitles' => ['hdmv_pgs_subtitle']]];
        yield 'a burned-in subtitle that is gone' => [['burnInSubtitle' => 'gone']];
        yield 'a file beside the video that changed' => [['subtitles' => ['side']]];
    }

    /** @param array<string, mixed> $choices */
    #[DataProvider('lostSubtitles')]
    public function testASubtitleTheSourceNoLongerHasFailsAsAChangedSource(array $choices): void
    {
        [$video, $source] = $this->source();
        $sidecar = $this->work . '/source.vtt';
        file_put_contents($sidecar, "WEBVTT\n\n00:05.000 --> 00:06.000\nChanged\n");
        $inventory = $this->fixtureInventory($video, $source, ['side' => [
            'asset' => ['codec' => 'webvtt', 'sourceKind' => 'sidecar', 'libraryId' => new Uuid(), 'resolvedPath' => $sidecar, 'sidecarContentDigest' => hash('xxh3', 'as it was')],
            'row' => [],
        ]]);

        self::assertEncodeFails(OfflineEncodeError::SourceChanged, fn () => $this->offlineEncode($video, $source, $inventory, $this->files())->encode($this->encodeRequest($video, $source, $choices), $this->monitor(), self::softwareEncoders()));
    }

    public function testAResumedDownloadReadsTheSourceAgainOnlyForASubtitleItDidNotFinish(): void
    {
        [$video, $source] = $this->source();
        $inventory = $this->fixtureInventory($video, $source);
        $request = $this->encodeRequest($video, $source, ['subtitles' => ['ass'], 'burnInSubtitle' => 'hdmv_pgs_subtitle']);
        $passes = [];
        $errors = ['Native execution deadline exceeded.'];
        ProcessExecutor::configureNativeExecution(new ScriptedNativeExecution(static function (string $arguments) use (&$passes, &$errors, $request): ?string {
            if (str_contains($arguments, $request->workDirectory . '/subtitle-') && str_contains($arguments, 'source.mkv') && !str_contains($arguments, 'chunk-')) {
                $passes[] = substr_count($arguments, '.part');

                return array_shift($errors);
            }

            return null;
        }));
        $encode = fn () => $this->offlineEncode($video, $source, $inventory)->encode($request, $this->monitor(), self::softwareEncoders());

        self::assertEncodeFails(OfflineEncodeError::RunTimeExceeded, $encode);
        self::assertSame([], glob($request->workDirectory . '/subtitle-*'), 'A pass that did not finish leaves nothing a resume could take for a subtitle.');
        $encode();
        self::assertSame([2, 2], $passes, 'One pass reads both streams.');
        $encode();
        self::assertSame([2, 2], $passes, 'Finished subtitles are not read again.');
        unlink(glob($request->workDirectory . '/subtitle-*.vtt')[0]);
        $encode();
        self::assertSame([2, 2, 1], $passes);
    }

    public function testASubtitleLeavesTheChunksHashAloneUntilItIsDrawn(): void
    {
        [$video, $source] = $this->source();
        $hash = function (array $choices, string $revision = 'r1') use ($video, $source): string {
            $request = $this->encodeRequest($video, $source, $choices);
            $this->offlineEncode($video, $source, $this->fixtureInventory($video, $source, revision: $revision))->encode($request, $this->monitor(), self::softwareEncoders());
            $manifest = json_decode((string) file_get_contents($request->workDirectory . '/chunks.json'), true, flags: JSON_THROW_ON_ERROR);

            return $manifest['closed'][0]['encoder'] ?? self::fail('No chunk closed.');
        };

        $plain = $hash([]);
        self::assertSame($plain, $hash(['subtitles' => ['ass']]));
        $drawn = $hash(['burnInSubtitle' => 'ass']);
        self::assertNotSame($plain, $drawn);
        self::assertNotSame($drawn, $hash(['burnInSubtitle' => 'hdmv_pgs_subtitle']));
        self::assertNotSame($drawn, $hash(['burnInSubtitle' => 'ass'], 'r2'), 'The same stream of another revision of the source.');
    }

    /**
     * @return iterable<string, array{string, list<string>, array<string, mixed>, float}> the subtitle, the video's
     *     encoding, the request's choices and the luma of the drawn subtitle as a share of the signal range
     */
    public static function drawnSubtitles(): iterable
    {
        $tagged = static fn (string $matrix, string $range = 'tv'): array => ['-c:v', 'libx264', '-preset', 'ultrafast', '-pix_fmt', 'yuv420p', '-bsf:v', sprintf('h264_metadata=colour_primaries=%1$d:transfer_characteristics=%1$d:matrix_coefficients=%1$d:video_full_range_flag=%2$d', $matrix === 'bt709' ? 1 : 6, $range === 'pc' ? 1 : 0)];
        $h264 = $tagged('bt709');
        $frame = 'color=c=0x202020:s=640x360:r=24:d=8';
        $fields = str_replace('r=24', 'r=48', $frame);
        // The script names no matrix, for which FFmpeg takes BT.601's as VSFilter does; the images take the picture's.
        [$yellow, $white, $cyan] = [0.886, 1.0, 0.7874];
        foreach (['ass' => $yellow, 'hdmv_pgs_subtitle' => $white, 'dvd_subtitle' => $cyan] as $key => $luma) {
            yield $key => [$key, [$frame, ...$h264], [], $luma];
            yield $key . ', scaled' => [$key, ['color=c=0x202020:s=1280x720:r=24:d=8', ...$h264], ['resolution' => '480p'], $luma];
            yield $key . ', anamorphic' => [$key, [$frame, '-vf', 'setsar=4/3', ...$h264], [], $luma];
            yield $key . ', interlaced' => [$key, [$fields, '-vf', 'interlace=scan=tff,setfield=tff', '-flags', '+ildct+ilme', ...$h264], [], $luma];
            yield $key . ', to a size' => [$key, [$frame, ...$h264], ['rateMode' => DownloadRateMode::Size, 'rateValue' => 800_000], $luma];
        }
        yield 'hdmv_pgs_subtitle on an untagged picture' => ['hdmv_pgs_subtitle', [$frame, '-c:v', 'libx264', '-preset', 'ultrafast', '-pix_fmt', 'yuv420p'], [], $white];
        yield 'dvd_subtitle on a BT.601 picture' => ['dvd_subtitle', [$frame, ...$tagged('smpte170m')], [], 0.701];
        $hdr = static fn (string $transfer): array => [$frame, '-vf', sprintf('format=yuv420p10le,setparams=color_primaries=bt2020:color_trc=%s:colorspace=bt2020nc:range=tv', $transfer), '-c:v', 'libx265', '-preset', 'ultrafast', '-x265-params', 'log-level=error'];
        foreach (['hevc', 'av1'] as $codec) {
            yield 'hdmv_pgs_subtitle in PQ, ' . $codec => ['hdmv_pgs_subtitle', $hdr('smpte2084'), ['videoCodec' => $codec, 'keepHdr' => true], 0.5807];
            yield 'hdmv_pgs_subtitle in HLG, ' . $codec => ['hdmv_pgs_subtitle', $hdr('arib-std-b67'), ['videoCodec' => $codec, 'keepHdr' => true], 0.75];
        }
        yield 'hdmv_pgs_subtitle, tone-mapped' => ['hdmv_pgs_subtitle', $hdr('smpte2084'), [], $white];
        yield 'ass, tone-mapped' => ['ass', $hdr('smpte2084'), [], $yellow];
    }

    /**
     * @param list<string> $picture the video's filter source and encoding
     * @param array<string, mixed> $choices
     */
    #[DataProvider('drawnSubtitles')]
    public function testASubtitleIsDrawnWhenAndWhereTheSourceShowsIt(string $key, array $picture, array $choices, float $luma): void
    {
        [$video, $source] = $this->source($picture);

        $output = $this->draw($video, $source, $key, $choices);

        $this->assertStairs($output, $luma, glyph: $key === 'ass', glyphWidth: str_contains(implode(' ', $picture), 'setsar=4/3') ? 0.75 : 1.0);
    }

    /** @return iterable<string, array{string, list<string>, list<string>, list<string>}> the subtitle, the video's encoding, and the input and output options of a second pass over the source */
    public static function unevenSources(): iterable
    {
        $encoding = ['-c:v', 'libx264', '-preset', 'ultrafast', '-pix_fmt', 'yuv420p'];
        $frame = 'color=c=0x202020:s=640x360:r=24:d=8';
        foreach (['ass', 'hdmv_pgs_subtitle'] as $key) {
            yield $key . ' over a rate that falls from 24 to 15 frames inside a cue' => [$key, [$frame, '-vf', "trim=end_frame=133,settb=1/90000,setpts='STARTPTS+if(lt(N,36),N*3750,135000+(N-36)*6000)'", '-fps_mode', 'passthrough', '-enc_time_base', '1/90000', ...$encoding], [], []];
            yield $key . ' over frames lost inside a cue' => [$key, [$frame, ...$encoding], [], ['-bsf:v', "noise=amount='if(between(n,30,32),1,0)'"]];
            yield $key . ' over a picture turned on its side' => [$key, [str_replace('640x360', '360x640', $frame), ...$encoding], ['-display_rotation:v:0', '90'], []];
        }
    }

    /**
     * The first cue lasts over the border between the first two chunks, the second over the next one.
     *
     * @param list<string> $picture
     * @param list<string> $input
     * @param list<string> $output
     */
    #[DataProvider('unevenSources')]
    public function testASubtitleOverAChunkBorderKeepsItsTimeWhenTheSourcesFramesAreUneven(string $key, array $picture, array $input, array $output): void
    {
        [, $even] = $this->source($picture);
        $source = $this->work . '/uneven.mkv';
        self::ffmpeg([...$input, '-i', $even, '-map', '0', '-c', 'copy', ...$output, $source]);

        $file = $this->draw(Video::create($source, 'content'), $source, $key, []);

        $plan = ChunkManifest::load($this->work . '/encode')?->plan;
        $frames = (int) self::probe($file)['streams'][0]['nb_frames'];
        self::assertSame($output === [], $frames === $plan?->frames(), 'FFmpeg decodes fewer frames than a damaged source has packets.');
        self::assertSame(in_array('passthrough', $picture, true), $plan?->constantRate === false);
        $this->assertStairs($file, $key === 'ass' ? 0.886 : 1.0, glyph: $key === 'ass');
    }

    /** @return iterable<string, array{string}> */
    public static function drawnFormats(): iterable
    {
        yield 'text' => ['ass'];
        yield 'images' => ['hdmv_pgs_subtitle'];
    }

    #[DataProvider('drawnFormats')]
    public function testASubtitleIsDrawnAfterLibplaceboMadeThePictureSdr(string $key): void
    {
        [$video, $source] = $this->source(['color=c=0x202020:s=640x360:r=24:d=8', '-vf', 'format=yuv420p10le,setparams=color_primaries=bt2020:color_trc=smpte2084:colorspace=bt2020nc:range=tv', '-c:v', 'libx265', '-preset', 'ultrafast', '-x265-params', 'log-level=error']);

        $output = $this->draw($video, $source, $key, [], [self::lavapipe()]);

        $this->assertStairs($output, $key === 'ass' ? 0.886 : 1.0, glyph: $key === 'ass');
    }

    /** @return iterable<string, array{string, float}> each HDR transfer with the signal BT.2408 puts reference white at */
    public static function hdrTransfers(): iterable
    {
        yield 'PQ' => ['smpte2084', 0.5807];
        yield 'HLG' => ['arib-std-b67', 0.75];
    }

    #[DataProvider('hdrTransfers')]
    public function testWhiteTextIsDrawnAtTheHdrReferenceWhite(string $transfer, float $luma): void
    {
        [$video, $source] = $this->source(['color=c=0x202020:s=640x360:r=24:d=8', '-vf', sprintf('format=yuv420p10le,setparams=color_primaries=bt2020:color_trc=%s:colorspace=bt2020nc:range=tv', $transfer), '-c:v', 'libx265', '-preset', 'ultrafast', '-x265-params', 'log-level=error']);
        $script = $this->work . '/white.ass';
        file_put_contents($script, str_replace(["\u{E000}", '&H0000FFFF'], ['{\p1}m 0 0 l 32 0 32 16 64 16 64 32 96 32 96 48 0 48', '&H00FFFFFF'], (string) file_get_contents(self::FIXTURES . '/qualification.en.sdh.ass')));
        $inventory = $this->inventory($video, $source, ['side' => ['asset' => ['codec' => 'ass', 'sourceKind' => 'sidecar', 'libraryId' => new Uuid(), 'resolvedPath' => $script], 'row' => []]]);
        $request = $this->encodeRequest($video, $source, ['videoCodec' => 'hevc', 'keepHdr' => true, 'burnInSubtitle' => 'side']);

        $this->offlineEncode($video, $source, $inventory, $this->files())->encode($request, $this->monitor(), self::softwareEncoders());

        $this->assertStairs($request->output, $luma);
    }

    public function testABluRayCanvasOverACroppedFilmStaysWholeInThePicture(): void
    {
        [$video, $source] = $this->source(['color=c=0x202020:s=640x272:r=24:d=8', '-c:v', 'libx264', '-preset', 'ultrafast', '-pix_fmt', 'yuv420p']);

        $output = $this->draw($video, $source, 'hdmv_pgs_subtitle', []);

        // The 640x360 canvas fits the 272 lines at 482x272, 78 from the left.
        [$luma] = $this->luma($output, [2.0]);
        $scale = 272 / 360;
        $at = static fn (int $x, int $y): float => $luma[(int) round($y * $scale)][78 + (int) round($x * $scale)];
        self::assertGreaterThan(0.9, $at(80, 62));
        self::assertLessThan(0.2, $at(110, 62));
        self::assertGreaterThan(0.9, $at(150, 94));
    }

    /**
     * Whether the file shows the stairs at 1-3 s and 5-7 s only, at their place in the picture.
     *
     * @param float $level the stairs' luma as a share of the signal range
     * @param float $glyphWidth the glyph's coded width as a share of the one it has with square pixels
     */
    private function assertStairs(string $output, float $level, bool $glyph = false, float $glyphWidth = 1.0): void
    {
        $across = static fn (int $x): int => 64 + (int) round($x * $glyphWidth);
        $on = $glyph ? [[$across(9), 62], [$across(9), 80], [$across(27), 80], [$across(45), 96]] : [[80, 62], [80, 78], [112, 78], [144, 94]];
        $off = $glyph ? [[$across(27), 62], [$across(45), 80], [$across(63), 96]] : [[112, 62], [144, 78], [180, 94]];
        $times = [0.5, 1.1, 1.9, 2.1, 2.9, 3.2, 4.5, 5.1, 6.1, 6.9, 7.5];
        foreach ($this->luma($output, $times) as $index => $luma) {
            $time = $times[$index];
            $shown = ($time > 1.0 && $time < 3.0) || ($time > 5.0 && $time < 7.0);
            [$height, $width] = [count($luma), count($luma[0])];
            $at = static fn (int $x, int $y): float => $luma[intdiv($y * $height, 360)][intdiv($x * $width, 640)];
            foreach ($on as [$x, $y]) {
                $expected = $shown ? $level : 0.0;
                self::assertEqualsWithDelta($expected, $at($x, $y), $shown ? 0.02 : 0.2, sprintf('At %.1f s and (%d, %d).', $time, $x, $y));
            }
            foreach ([...$off, [70, 46], [70, 110], [48, 94]] as [$x, $y]) {
                self::assertLessThan(0.2, $at($x, $y), sprintf('Beside the stairs at %.1f s and (%d, %d).', $time, $x, $y));
            }
        }
    }

    /**
     * The luma of the frames shown at some times of the file, as a share of the signal range, by line.
     *
     * @param list<float> $times in ascending order
     * @return list<list<list<float>>>
     */
    private function luma(string $path, array $times): array
    {
        $raw = $this->work . '/frames.raw';
        $stream = self::probe($path)['streams'][0];
        $tenBit = str_contains($stream['pix_fmt'], '10');
        $frames = array_map(static fn (float $time): string => sprintf('eq(n\,%d)', (int) round($time * 24)), $times);
        self::ffmpeg(['-i', $path, '-vf', sprintf('fps=24:start_time=0,select=%s,extractplanes=y', implode('+', $frames)), '-fps_mode', 'passthrough', '-f', 'rawvideo', $raw]);
        $levels = array_map(
            static fn (int $value): float => ($value / ($tenBit ? 4 : 1) - 16) / 219,
            array_values(unpack($tenBit ? 'v*' : 'C*', (string) file_get_contents($raw)) ?: []),
        );
        self::assertCount(count($times) * $stream['width'] * $stream['height'], $levels);

        return array_chunk(array_chunk($levels, $stream['width']), $stream['height']);
    }

    /**
     * A download with the fixture's subtitle drawn into chunks of two seconds, so that chunks start inside its cues.
     *
     * @param array<string, mixed> $choices
     * @param list<LibplaceboDevice> $devices
     */
    private function draw(Video $video, string $source, string $key, array $choices, array $devices = []): string
    {
        $request = $this->encodeRequest($video, $source, ['burnInSubtitle' => $key, ...$choices]);

        $this->offlineEncode($video, $source, $this->fixtureInventory($video, $source), planner: new ChunkPlanner(chunkSeconds: 2.0, tailChunkSeconds: 2.0))
            ->encode($request, $this->monitor(), self::softwareEncoders($devices));

        self::assertGreaterThan(2, count(ChunkManifest::load($request->workDirectory)?->plan->chunks ?? []));

        return $request->output;
    }

    /**
     * Eight seconds of a dark picture that starts at VIDEO_START, with the fixture's ASS, PGS and DVD
     * subtitles and font.
     *
     * @param list<string> $picture the video's filter source and encoding
     * @return array{Video, string}
     */
    private function source(array $picture = ['color=c=0x202020:s=640x360:r=24:d=8', '-c:v', 'libx264', '-preset', 'ultrafast', '-pix_fmt', 'yuv420p']): array
    {
        $source = $this->work . '/source.mkv';
        $filter = array_shift($picture);
        self::ffmpeg([
            '-itsoffset', (string) self::VIDEO_START, '-f', 'lavfi', '-i', $filter,
            '-itsoffset', (string) self::VIDEO_START, '-i', self::FIXTURES . '/qualification.mkv',
            '-map', '0:v', '-map', '1:3', '-map', '1:6', '-map', '1:7', '-map', '1:t', '-g', '24', ...$picture, '-c:s', 'copy', '-c:t', 'copy', $source,
        ]);

        return [Video::create($source, 'content'), $source];
    }

    /** @param array<string, array{asset: array<string, mixed>, row: array<string, mixed>}> $more */
    private function fixtureInventory(Video $video, string $source, array $more = [], string $revision = 'r1'): VideoSubtitleInventoryPort
    {
        $tracks = ['font' => ['asset' => ['codec' => 'ttf', 'sourceKind' => 'font', 'streamIndex' => self::FONT_STREAM], 'row' => null], ...$more];
        foreach (self::STREAMS as $codec => $index) {
            $tracks[$codec] = [
                'asset' => ['codec' => $codec, 'sourceKind' => 'embedded', 'streamIndex' => $index, 'fontKeys' => $codec === 'ass' ? ['font'] : []],
                'row' => ['isText' => $codec === 'ass'],
            ];
        }

        return $this->inventory($video, $source, $tracks, $revision);
    }

    /** @param array<string, array{asset: array<string, mixed>, row: array<string, mixed>|null}> $tracks by key; a font has no row */
    private function inventory(Video $video, string $source, array $tracks, string $revision = 'r1'): VideoSubtitleInventoryPort
    {
        $rows = [];
        $assets = [];
        foreach ($tracks as $key => ['asset' => $asset, 'row' => $row]) {
            $assets[$key] = new VideoSubtitleAsset(...['source' => self::sourceMetadata($video, $source), 'key' => $key, 'revision' => $revision, ...$asset]);
            if ($row !== null) {
                $rows[] = ['key' => $key, 'language' => 'und', 'title' => '', 'isForced' => false, 'isSdh' => false, 'isText' => true, ...$row];
            }
        }
        $inventory = $this->createStub(VideoSubtitleInventoryPort::class);
        $inventory->method('tracks')->willReturn($rows);
        $inventory->method('resolve')->willReturnCallback(static fn (PublicId $id, LibraryReadScope $scope, string $key): ?VideoSubtitleAsset => $assets[$key] ?? null);

        return $inventory;
    }

    private function files(): LibraryMediaFilesInterface
    {
        $files = $this->createStub(LibraryMediaFilesInterface::class);
        $files->method('readSidecar')->willReturnCallback(static fn (Uuid $library, string $path): string => (string) file_get_contents($path));

        return $files;
    }

    /** @return list<string> the subtitle track's cues as SubRip writes them */
    private function cues(string $path, int $ordinal): array
    {
        $srt = $this->work . '/cues.srt';
        self::ffmpeg(['-i', $path, '-map', '0:s:' . $ordinal, '-c:s', 'srt', $srt]);
        $cues = trim((string) file_get_contents($srt));

        return array_map(
            static fn (string $cue): string => substr($cue, strpos($cue, "\n") + 1),
            explode("\n\n", $cues),
        );
    }
}
