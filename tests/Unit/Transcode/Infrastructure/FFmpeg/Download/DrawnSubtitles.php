<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transcode\Infrastructure\FFmpeg\Download;

use App\Catalog\Application\Dto\VideoSubtitleAsset;
use App\Catalog\Application\Port\VideoSubtitleInventoryPort;
use App\Catalog\Domain\Model\Video;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use App\Transcode\Application\DTO\QualifiedDownloadEncoders;
use App\Transcode\Infrastructure\FFmpeg\Download\ChunkManifest;
use App\Transcode\Infrastructure\FFmpeg\Download\ChunkPlanner;

/**
 * Downloads with the qualification fixture's subtitles drawn into the picture. The fixture shows stairs
 * at 1-3 s and 5-7 s at (64, 54) of 640x360: a picture 32, 64 and 96 wide in steps of 16 lines, or a
 * glyph 18, 36 and 54 wide in steps of 18.
 */
trait DrawnSubtitles
{
    use DownloadMedia;

    private const string FIXTURES = __DIR__ . '/../../../../../Fixtures/Transcode/Subtitles/media';

    private const int VIDEO_START = 4;

    /** The fixture's subtitle streams in the sources made here, by the key the catalog gives them. */
    private const array STREAMS = ['ass' => 1, 'hdmv_pgs_subtitle' => 2, 'dvd_subtitle' => 3];

    private const int FONT_STREAM = 4;

    /**
     * Whether the file shows the stairs at 1-3 s and 5-7 s only, at their place in the picture.
     *
     * @param float $level the stairs' luma as a share of the signal range
     * @param float $glyphWidth the glyph's coded width as a share of the one it has with square pixels
     * @param float $from the time of the fixture the file starts at
     */
    private function assertStairs(string $output, float $level, bool $glyph = false, float $glyphWidth = 1.0, float $from = 0.0): void
    {
        $across = static fn (int $x): int => 64 + (int) round($x * $glyphWidth);
        $on = $glyph ? [[$across(9), 62], [$across(9), 80], [$across(27), 80], [$across(45), 96]] : [[80, 62], [80, 78], [112, 78], [144, 94]];
        $off = $glyph ? [[$across(27), 62], [$across(45), 80], [$across(63), 96]] : [[112, 62], [144, 78], [180, 94]];
        $times = array_filter([0.5, 1.1, 1.9, 2.1, 2.9, 3.2, 4.5, 5.1, 6.1, 6.9, 7.5], static fn (float $time): bool => $time >= $from) |> array_values(...);
        foreach ($this->luma($output, array_map(static fn (float $time): float => $time - $from, $times)) as $index => $luma) {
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
     */
    private function draw(Video $video, string $source, string $key, array $choices, ?QualifiedDownloadEncoders $qualified = null): string
    {
        $request = $this->encodeRequest($video, $source, ['burnInSubtitle' => $key, ...$choices]);

        $this->offlineEncode($video, $source, $this->fixtureInventory($video, $source), planner: new ChunkPlanner(chunkSeconds: 2.0, tailChunkSeconds: 2.0))
            ->encode($request, $this->monitor(), $qualified ?? self::softwareEncoders());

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
}
