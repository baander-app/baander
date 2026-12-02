<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\FFmpeg;

use App\Catalog\Application\Dto\VideoSourceMetadata;
use App\Shared\Domain\ValueObject\DiscFormat;
use App\Shared\Domain\ValueObject\DiscTitle;
use InvalidArgumentException;

/**
 * The library video source one FFmpeg or ffprobe input opens: a media file, or one title of a disc
 * backup. A disc path is the ISO image, the `VIDEO_TS` folder of a DVD, or the folder that holds a
 * Blu-ray `BDMV`; FFmpegArguments::videoSourceClause() adds the demuxer, title and protocol options.
 */
final readonly class VideoSourceInput
{
    private const int LAST_ENTRY_CHAPTER = 99;

    /**
     * @param list<float> $chapterStarts a DVD title's chapter starts in seconds on its timeline, chapter N
     *                                   at index N-1, as the disc's title table states them
     * @param list<array{search: float, start: float}> $entryPoints the times a DVD time search reaches exactly,
     *                                   each with where the keyframe it lands on plays in the title
     */
    private function __construct(
        public string $path,
        public ?DiscTitle $discTitle,
        public array $chapterStarts = [],
        public array $entryPoints = [],
    ) {
        if ($path === '') {
            throw new InvalidArgumentException('A video source input needs a path.');
        }
        if (($chapterStarts !== [] || $entryPoints !== []) && $discTitle?->format !== DiscFormat::Dvd) {
            throw new InvalidArgumentException('Only a DVD title opens at a chapter or entry point.');
        }
        $previous = 0.0;
        foreach ($chapterStarts as $index => $start) {
            if (!is_finite($start) || $start < $previous || ($index === 0 && $start !== 0.0)) {
                throw new InvalidArgumentException('Chapter starts must ascend from a first chapter at zero.');
            }
            $previous = $start;
        }
        $previous = null;
        foreach ($entryPoints as $point) {
            if (
                !is_finite($point['search']) || !is_finite($point['start']) || $point['search'] < 0.0 || $point['start'] < 0.0
                || ($previous !== null && ($point['search'] <= $previous['search'] || $point['start'] <= $previous['start']))
            ) {
                throw new InvalidArgumentException('Entry points must ascend in search time and start.');
            }
            $previous = $point;
        }
    }

    public static function file(string $path): self
    {
        return new self($path, null);
    }

    /**
     * @param list<float> $chapterStarts
     * @param list<array{search: float, start: float}> $entryPoints
     */
    public static function disc(string $path, DiscTitle $title, array $chapterStarts = [], array $entryPoints = []): self
    {
        return $title->format === DiscFormat::Dvd ? new self($path, $title, $chapterStarts, $entryPoints) : new self($path, $title);
    }

    public static function of(VideoSourceMetadata $source): self
    {
        return $source->discTitle === null
            ? self::file($source->filePath)
            : self::disc($source->filePath, $source->discTitle, $source->chapterStarts, $source->entryPoints);
    }

    public function isDisc(): bool
    {
        return $this->discTitle !== null;
    }

    public function isDvdTitle(): bool
    {
        return $this->discTitle?->format === DiscFormat::Dvd;
    }

    /**
     * The last listed chapter that starts at or before a position and that FFmpeg's DVD demuxer can
     * enter, as its number and start; chapter 1 at zero when no chapter is listed. The demuxer's
     * entry chapter option stops at 99, while a title table can list more.
     *
     * @return array{int, float}
     */
    public function entryChapterAt(float $position): array
    {
        $chapter = [1, 0.0];
        foreach (array_slice($this->chapterStarts, 0, self::LAST_ENTRY_CHAPTER) as $index => $start) {
            if ($start > $position) {
                break;
            }
            $chapter = [$index + 1, $start];
        }

        return $chapter;
    }

    /**
     * Where a DVD title is entered to play a position: the entry chapter, the time search to run there
     * or null for none, and where the first keyframe read then plays in the title. The latest entry
     * point at or before the position wins, and the first one when the position precedes them all;
     * a chapter that starts later wins, such as one in a program chain the entry points do not cover.
     * Without entry points a chapter's first keyframe is taken to play at the chapter start.
     *
     * @return array{int, ?float, float}
     */
    public function entryAt(float $position): array
    {
        [$chapter, $chapterStart] = $this->entryChapterAt($position);
        $point = $this->entryPoints[0] ?? null;
        foreach ($this->entryPoints as $candidate) {
            if ($candidate['start'] > $position) {
                break;
            }
            $point = $candidate;
        }

        return $point === null || $chapterStart > $point['start']
            ? [$chapter, null, $chapterStart]
            : [1, $point['search'] > 0.0 ? $point['search'] : null, $point['start']];
    }

    /** The same title at another path, such as the placeholder a presentation fingerprint is derived from. */
    public function at(string $path): self
    {
        return new self($path, $this->discTitle, $this->chapterStarts, $this->entryPoints);
    }
}
