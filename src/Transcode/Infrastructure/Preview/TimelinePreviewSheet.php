<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\Preview;

use App\Transcode\Application\Command\PrepareTimelinePreview;
use App\Transcode\Domain\ValueObject\ColorSpace;
use App\Transcode\Domain\ValueObject\ToneMapMethod;
use App\Transcode\Infrastructure\FFmpeg\FFmpegArguments;
use App\Transcode\Infrastructure\FFmpeg\FFmpegInputKind;
use App\Transcode\Infrastructure\FFmpeg\LocalProcessTimeoutException;
use App\Transcode\Infrastructure\FFmpeg\ProcessExecutor;
use App\Transcode\Infrastructure\FFmpeg\VideoFilterBuilder;
use Symfony\Component\DependencyInjection\Attribute\Exclude;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;

/**
 * The contact sheet of one film: equal cells that each show the middle of their part of it.
 *
 * FFmpeg seeks to each picture, because decoding a film whole takes minutes. The finished pictures lie
 * beside the sheet, so the work can stop after any of them and go on later.
 */
#[Exclude]
final readonly class TimelinePreviewSheet
{
    public const int COLUMNS = 10;
    public const int WIDTH = 160;
    public const int HEIGHT = 90;

    private const int MAX_CELLS = 100;

    /** The shortest part of a film a cell stands for, and about the longest distance between two keyframes. */
    private const float SECONDS_PER_CELL = 10.0;

    private const int MAX_BYTES = 4_000_000;

    /** For decoding from a keyframe to the middle of the cell. */
    private const int EXACT_SECONDS = 3;

    /** For one keyframe, which a file without an index makes FFmpeg read up to. */
    private const int KEYFRAME_SECONDS = 30;

    /** The cell from which on a seek that ends at the film's beginning is no long distance between two keyframes. */
    private const int SEEKS_BY = 5;

    private int $cells;
    private float $interval;

    /** @param string $base the path of the sheet and its pictures, without their extensions */
    public function __construct(
        private PrepareTimelinePreview $film,
        private string $base,
    ) {
        $this->cells = self::cells($film->duration);
        $this->interval = $film->duration / $this->cells;
    }

    public static function cells(float $duration): int
    {
        return min(self::MAX_CELLS, max(1, (int) ceil($duration / self::SECONDS_PER_CELL)));
    }

    /**
     * Makes the pictures that are missing for as long as the turn lasts, but at least one, and the sheet
     * after the last.
     *
     * @param \Closure(): bool $continue asked while FFmpeg runs; false ends the work
     * @return bool whether the sheet is finished
     */
    public function draw(int $turnSeconds, \Closure $continue): bool
    {
        $turnEnds = hrtime(true) + $turnSeconds * 1_000_000_000;
        $drawn = 0;
        for ($cell = 0; $cell < $this->cells; $cell++) {
            if (is_file($this->path($cell))) {
                continue;
            }
            if ($drawn++ > 0 && hrtime(true) >= $turnEnds) {
                return false;
            }
            $this->picture($cell, $continue);
        }
        $input = FFmpegArguments::inputClause(str_replace('%', '%%', $this->base) . '.%03d.jpeg', FFmpegInputKind::TimelinePreviewPictures);
        $layout = sprintf('tile=%dx%d:nb_frames=%d', self::COLUMNS, (int) ceil($this->cells / self::COLUMNS), $this->cells);
        if ($this->write([...$input, '-vf', $layout, '-q:v', '5'], $this->base . '.jpg', self::KEYFRAME_SECONDS, $continue) === null) {
            throw new \RuntimeException('Timeline preview generation failed.');
        }
        foreach (range(0, $this->cells - 1) as $cell) {
            unlink($this->path($cell));
        }

        return true;
    }

    /**
     * A picture of a film with long cells is the last keyframe before the middle of its cell. In a short
     * film that could lie several cells away, so there the picture is exact unless decoding takes too long.
     *
     * @param \Closure(): bool $continue
     */
    private function picture(int $cell, \Closure $continue): void
    {
        $filters = [sprintf('scale=%d:%d:force_original_aspect_ratio=decrease:force_divisible_by=2:reset_sar=1', self::WIDTH, self::HEIGHT)];
        if ($this->film->hdr !== null) {
            $filters[] = VideoFilterBuilder::softwareToneMap(ToneMapMethod::Hable, ColorSpace::fromArray($this->film->hdr), ColorSpace::bt709());
        }
        $filters[] = sprintf('pad=%d:%d:(ow-iw)/2:(oh-ih)/2', self::WIDTH, self::HEIGHT);
        $seek = ['-threads', '1', '-seek_timestamp', '1', '-ss', sprintf('%.6F', $this->film->origin + ($cell + 0.5) * $this->interval)];
        $output = [
            ...FFmpegArguments::inputClause($this->film->path, FFmpegInputKind::LibraryVideo),
            '-map', '0:' . $this->film->videoStreamIndex, '-an', '-sn', '-vf', implode(',', $filters), '-q:v', '2',
        ];
        $path = $this->path($cell);
        if ($this->interval <= self::SECONDS_PER_CELL && $this->write([...$seek, ...$output], $path, self::EXACT_SECONDS, $continue) !== null) {
            return;
        }
        // The keyframe lies before the time sought, and FFmpeg would drop it as too early.
        $keyframe = [
            ...$seek, '-noaccurate_seek', '-skip_frame', 'nokey', ...$output, '-fps_mode', 'passthrough',
            '-stats_enc_pre:v', 'pipe:1', '-stats_enc_pre_fmt:v', '{t}',
        ];
        $distance = $this->write($keyframe, $path, self::KEYFRAME_SECONDS, $continue, mustEndInTime: true);
        if ($cell >= self::SEEKS_BY && $this->endsAtTheBeginning($cell, $distance)) {
            @unlink($path);
            throw new UnrecoverableMessageHandlingException('FFmpeg finds no picture past the beginning of the film.');
        }
        // Without a picture the film is damaged here, or its picture ends before its sound.
        if ($distance === null && ($cell === 0 || !$this->repeat($cell))) {
            throw new \RuntimeException('Timeline preview generation failed.');
        }
    }

    /**
     * Whether FFmpeg cannot seek in the film. In an AVI without an index every seek ends at the first
     * picture, and a film that refreshes its picture in parts has no keyframe after the first.
     *
     * @param ?string $distance the seconds from the time sought to the picture found, null without one
     */
    private function endsAtTheBeginning(int $cell, ?string $distance): bool
    {
        return $distance === null
            ? hash_file('xxh3', $this->path($cell - 1)) === hash_file('xxh3', $this->path(0))
            : (float) $distance < -($cell - 0.5) * $this->interval;
    }

    private function repeat(int $cell): bool
    {
        $part = $this->part();

        return copy($this->path($cell - 1), $part) && rename($part, $this->path($cell));
    }

    /**
     * @param list<string> $arguments
     * @param \Closure(): bool $continue
     * @return ?string what FFmpeg printed when it wrote the picture, null when it did not
     */
    private function write(array $arguments, string $path, int $seconds, \Closure $continue, bool $mustEndInTime = false): ?string
    {
        $part = $this->part();
        $command = [
            '/usr/bin/ffmpeg', '-nostdin', '-v', 'fatal', '-y', ...$arguments,
            '-frames:v', '1', '-fs', (string) self::MAX_BYTES, '-f', 'image2', '-update', '1', '-c:v', 'mjpeg', $part,
        ];
        try {
            $result = ProcessExecutor::exec($command, $seconds, $continue);
            if (!$continue()) {
                throw new \RuntimeException('Timeline preview generation stopped.');
            }
            if ($mustEndInTime && ProcessExecutor::reachedDeadline($result['error'])) {
                throw new LocalProcessTimeoutException($result['error']);
            }
            clearstatcache(true, $part);
            $size = is_file($part) ? (int) filesize($part) : 0;

            return $result['code'] === 0 && $size > 0 && $size <= self::MAX_BYTES && rename($part, $path) ? $result['output'] : null;
        } catch (LocalProcessTimeoutException $timeout) {
            // A retry would take as long; the next viewer of the film asks for its preview again.
            return $mustEndInTime ? throw new UnrecoverableMessageHandlingException('A keyframe of the film took too long.', previous: $timeout) : null;
        } finally {
            @unlink($part);
        }
    }

    /** A name that no picture has until it is whole. */
    private function part(): string
    {
        return $this->base . '.' . bin2hex(random_bytes(8)) . '.part';
    }

    private function path(int $cell): string
    {
        return sprintf('%s.%03d.jpeg', $this->base, $cell);
    }
}
