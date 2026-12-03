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
     * How far before a position a Blu-ray title is entered. An EP map time lies up to 5.7 ms before its
     * keyframe, FFmpeg's start time can precede the playlist's first keyframe, and the audio read after
     * a keyframe can start some milliseconds after it; a second covers all three.
     */
    public const float BLURAY_ENTRY_LEAD = 1.0;

    /**
     * @param list<float> $chapterStarts a DVD title's chapter starts in seconds on its timeline, chapter N
     *                                   at index N-1, as the disc's title table states them
     * @param list<array{search: float, start: float}> $entryPoints the times a DVD time search reaches exactly,
     *                                   each with where the keyframe it lands on plays in the title
     * @param list<array{offset: int, start: float}> $blurayEntryPoints the byte offsets into a Blu-ray playlist's
     *                                   stream at which a keyframe starts, each with the title time the
     *                                   playlist's EP map gives it, which lies at most 5.7 ms before the keyframe
     * @param float|null $keyframeGap the longest stretch of a Blu-ray playlist between the keyframes its EP map
     *                                lists, stated with its entry points
     */
    private function __construct(
        public string $path,
        public ?DiscTitle $discTitle,
        public array $chapterStarts = [],
        public array $entryPoints = [],
        public array $blurayEntryPoints = [],
        public ?float $keyframeGap = null,
    ) {
        if ($path === '') {
            throw new InvalidArgumentException('A video source input needs a path.');
        }
        if (($chapterStarts !== [] || $entryPoints !== []) && $discTitle?->format !== DiscFormat::Dvd) {
            throw new InvalidArgumentException('Only a DVD title opens at a chapter or entry point.');
        }
        if (($blurayEntryPoints !== [] || $keyframeGap !== null) && $discTitle?->format !== DiscFormat::Bluray) {
            throw new InvalidArgumentException('Only a Blu-ray title opens at a byte offset.');
        }
        if (($blurayEntryPoints === []) !== ($keyframeGap === null) || ($keyframeGap !== null && (!is_finite($keyframeGap) || $keyframeGap <= 0.0))) {
            throw new InvalidArgumentException('A Blu-ray title states its keyframe gap with its entry points.');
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
        $previous = null;
        foreach ($blurayEntryPoints as $point) {
            if (
                $point['offset'] < 0 || !is_finite($point['start']) || $point['start'] < 0.0
                || ($previous !== null && ($point['offset'] <= $previous['offset'] || $point['start'] <= $previous['start']))
            ) {
                throw new InvalidArgumentException('Entry points must ascend in offset and start.');
            }
            $previous = $point;
        }
    }

    public static function file(string $path): self
    {
        return new self($path, null);
    }

    /**
     * A disc title keeps what its format enters by: a DVD title its chapter starts and time searches, a
     * Blu-ray title its byte offsets and keyframe gap.
     *
     * @param list<float> $chapterStarts
     * @param list<array{search: float, start: float}>|list<array{offset: int, start: float}> $entryPoints
     */
    public static function disc(string $path, DiscTitle $title, array $chapterStarts = [], array $entryPoints = [], ?float $keyframeGap = null): self
    {
        return match ($title->format) {
            DiscFormat::Dvd => new self($path, $title, $chapterStarts, self::timeSearches($entryPoints)),
            DiscFormat::Bluray => new self($path, $title, blurayEntryPoints: self::byteOffsets($entryPoints), keyframeGap: $keyframeGap),
        };
    }

    public static function of(VideoSourceMetadata $source): self
    {
        return $source->discTitle === null
            ? self::file($source->filePath)
            : self::disc($source->filePath, $source->discTitle, $source->chapterStarts, $source->entryPoints, $source->keyframeGap);
    }

    public function isDisc(): bool
    {
        return $this->discTitle !== null;
    }

    public function isDvdTitle(): bool
    {
        return $this->discTitle?->format === DiscFormat::Dvd;
    }

    /** Whether a Blu-ray title is entered by byte offset, which the disc reader listed for it. */
    public function entersByOffset(): bool
    {
        return $this->blurayEntryPoints !== [];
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

    /**
     * The Blu-ray entry point to read from to play a position: the latest one at least
     * BLURAY_ENTRY_LEAD before it, or null to read the title from its start.
     *
     * @return array{offset: int, start: float}|null
     */
    public function blurayEntryBefore(float $position): ?array
    {
        $entry = null;
        foreach ($this->blurayEntryPoints as $candidate) {
            if ($candidate['start'] > $position - self::BLURAY_ENTRY_LEAD) {
                break;
            }
            $entry = $candidate;
        }

        return $entry;
    }

    /** The same title at another path, such as the placeholder a presentation fingerprint is derived from. */
    public function at(string $path): self
    {
        return new self($path, $this->discTitle, $this->chapterStarts, $this->entryPoints, $this->blurayEntryPoints, $this->keyframeGap);
    }

    /**
     * @param list<array{search: float, start: float}>|list<array{offset: int, start: float}> $entryPoints
     * @return list<array{search: float, start: float}>
     */
    private static function timeSearches(array $entryPoints): array
    {
        return array_map(
            static fn(array $point): array => array_key_exists('search', $point)
                ? ['search' => $point['search'], 'start' => $point['start']]
                : throw new InvalidArgumentException('A DVD entry point names a time search.'),
            $entryPoints,
        );
    }

    /**
     * @param list<array{search: float, start: float}>|list<array{offset: int, start: float}> $entryPoints
     * @return list<array{offset: int, start: float}>
     */
    private static function byteOffsets(array $entryPoints): array
    {
        return array_map(
            static fn(array $point): array => array_key_exists('offset', $point)
                ? ['offset' => $point['offset'], 'start' => $point['start']]
                : throw new InvalidArgumentException('A Blu-ray entry point names a byte offset.'),
            $entryPoints,
        );
    }
}
