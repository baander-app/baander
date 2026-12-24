<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\FFmpeg;

use InvalidArgumentException;

/**
 * The options that open a library video source at a position for an encode: one input for the
 * video and one for the audio, each sought to the position, with the filters that place it.
 *
 * A source whose video timestamps start at a verified origin is read with copied timestamps, moved
 * so the position plays at zero. Sparse video, under one frame per second, is normalized to one
 * frame per second and its audio keeps one frame interval of preroll. A DVD title, or a Blu-ray
 * title with entry points, is entered where its timeline is known exactly, and its lead filters
 * place the position.
 */
final readonly class SourceInputClauses
{
    /**
     * @param bool $sparse whether the video runs under one frame per second
     * @param bool $copiesTimestamps whether the inputs keep the source's timestamps, moved by their offsets;
     *                               the video input's options include `-copyts` then, which applies to every input
     * @param float $sourceStart the position the encode starts at, in seconds from the source's start
     * @param float $videoShift the seconds by which the video filters move the video input's timestamps; another
     *                          stream of that input moves by them too
     * @param list<string> $videoInput the video input's options, ending with its `-i`
     * @param list<string> $audioSeek the audio input's timing options, which precede its decoder selection
     * @param list<string> $audioInput the options that open the audio input, ending with its `-i`
     * @param ?float $audioCut where a copied audio track, which takes no filter, is cut instead: the output `-ss`
     *                         that places it as the audio filters place a converted one; null when no filter or
     *                         no such cut places it
     */
    private function __construct(
        public bool $sparse,
        public bool $copiesTimestamps,
        public float $sourceStart,
        public string $videoFilters,
        public string $audioFilters,
        public float $videoShift,
        public array $videoInput,
        public array $audioSeek,
        public array $audioInput,
        public ?float $audioCut,
    ) {
    }

    /**
     * @param float $sourceStart the position to start at, zero to read from the start
     * @param float $sourceFrameRate the probed video frame rate, zero when unknown
     * @param ?float $sourceTimestampOrigin the verified start of the source's video timestamps
     * @param ?float $sourceStartTime the start time FFmpeg reads from the source opened at its head; a
     *                                Blu-ray title with entry points is entered on that clock
     * @param bool $trimsLead whether a filter drops the video before the position in a source with a timestamp
     *                        origin, so that every frame from the position on is kept: FFmpeg's accurate seek
     *                        compares the moved timestamps with the position and drops them all
     */
    public static function open(
        VideoSourceInput $source,
        float $sourceStart,
        string $videoFilters = '',
        string $audioFilters = '',
        bool $hasAudio = true,
        float $sourceFrameRate = 0.0,
        ?float $sourceTimestampOrigin = null,
        int $audioOffsetMs = 0,
        ?float $sourceStartTime = null,
        bool $trimsLead = false,
    ): self {
        if ($audioOffsetMs < -10000 || $audioOffsetMs > 10000 || (!$hasAudio && $audioOffsetMs !== 0)) {
            throw new InvalidArgumentException('Invalid source audio correction.');
        }
        if (!is_finite($sourceStart) || $sourceStart < 0.0) {
            throw new InvalidArgumentException('Invalid source start.');
        }
        if ($sourceTimestampOrigin !== null && (!is_finite($sourceTimestampOrigin) || $sourceTimestampOrigin < 0.0)) {
            throw new InvalidArgumentException('Invalid source timestamp origin.');
        }
        $dvd = $source->isDvdTitle();
        if ($dvd && $sourceTimestampOrigin !== null) {
            throw new InvalidArgumentException('A DVD title timeline starts at zero.');
        }
        if ($sourceStartTime !== null && (!is_finite($sourceStartTime) || $sourceStartTime < 0.0)) {
            throw new InvalidArgumentException('Invalid source start time.');
        }
        $sparse = is_finite($sourceFrameRate) && $sourceFrameRate > 0.0 && $sourceFrameRate < 1.0;
        $seeking = $sourceStart > 0.0;
        // A Blu-ray title's time seek searches the whole title; one with entry points is entered by offset.
        $bluray = $seeking && $source->entersByOffset() && $sourceStartTime !== null && $sourceTimestampOrigin === null;
        // Seek the audio source before applying its source-clock correction.
        // Positive correction retains the preceding content at a video seek;
        // only a source-start clamp introduces leading silence. Sparse video cues
        // can follow newer audio packets, so the audio keeps one frame interval of
        // preroll without changing the encode's clock.
        $audioOffset = $audioOffsetMs / 1000;
        $audioStart = max(0.0, $sourceStart - $audioOffset - ($sparse && $seeking ? 1 / $sourceFrameRate : 0.0));
        if ($sparse) {
            $videoFilters = self::chain([$videoFilters, 'fps=1:start_time=0:round=up']);
            if ($seeking && $hasAudio) {
                $audioFilters = self::chain(['atrim=start=0', $audioFilters]);
            }
        }
        $videoInput = $audioInput = null;
        $videoShift = 0.0;
        $audioCut = null;
        // An output seek moves the timestamps by the cut itself, so a corrected or prerolled track needs its filters.
        $cuts = $audioFilters === '' && $audioStart === $sourceStart;
        if ($dvd) {
            [$videoInput, $lead, $videoShift] = self::dvdTitleOpening($source, $sourceStart, 0.0, 'trim', 'setpts');
            $videoFilters = self::chain([$lead, $videoFilters]);
            [$audioInput, $lead] = self::dvdTitleOpening($source, $audioStart, $audioStart - $sourceStart + $audioOffset, 'atrim', 'asetpts');
            $audioFilters = self::chain([$lead, $audioFilters]);
            $entryStart = $source->entryAt($audioStart)[2];
            $audioCut = $cuts && $entryStart < $audioStart ? $audioStart - $entryStart : null;
        } elseif ($bluray) {
            // Timestamps stay on the title's clock, shifted so that the start plays at zero.
            $clock = $sourceStartTime + $sourceStart;
            $videoInput = ['-copyts', ...self::blurayTitleOpening($source, $sourceStart, $clock)];
            $videoFilters = self::chain(['trim=start=0', $videoFilters]);
            $audioInput = self::blurayTitleOpening($source, $audioStart, $clock - $audioOffset);
            $lead = sprintf('atrim=start=%.6f', $audioStart - $sourceStart + $audioOffset);
            $audioFilters = self::chain([$lead, $audioFilters]);
            // The timestamps are on the title's clock already, moved so that the start is zero.
            $audioCut = $cuts ? 0.0 : null;
        }

        $entered = $dvd || $bluray;
        $seekInput = !$entered && $seeking && !($sourceTimestampOrigin !== null && $sparse && $sourceStart < 1 / $sourceFrameRate);
        $trims = $trimsLead && $sourceTimestampOrigin !== null && $seekInput && !$sparse;
        if ($trims) {
            $videoFilters = self::chain(['trim=start=0', $videoFilters]);
        }
        $video = [];
        if ($sourceTimestampOrigin !== null) {
            array_push($video, '-copyts', '-seek_timestamp', '1', '-itsoffset', sprintf('%.6f', -($sourceTimestampOrigin + $sourceStart)));
        }
        if ($seekInput) {
            array_push($video, '-ss', sprintf('%.6f', ($sourceTimestampOrigin ?? 0.0) + $sourceStart), ...($sparse || $trims ? ['-noaccurate_seek'] : []));
        }

        $audioSeek = [];
        if ($sourceTimestampOrigin !== null) {
            array_push($audioSeek, '-seek_timestamp', '1', '-itsoffset', sprintf('%.6f', -($sourceTimestampOrigin + $sourceStart) + $audioOffset));
        } elseif (!$entered && $audioStart - $sourceStart + $audioOffset !== 0.0) {
            array_push($audioSeek, '-itsoffset', sprintf('%.6f', $audioStart - $sourceStart + $audioOffset));
        }
        if (!$entered && $audioStart > 0.0) {
            array_push($audioSeek, '-ss', sprintf('%.6f', ($sourceTimestampOrigin ?? 0.0) + $audioStart), ...($sparse ? ['-noaccurate_seek'] : []));
        }

        return new self(
            $sparse,
            $sourceTimestampOrigin !== null || $bluray,
            $sourceStart,
            $videoFilters,
            $audioFilters,
            $videoShift,
            [...$video, ...($videoInput ?? FFmpegArguments::videoSourceClause($source))],
            $audioSeek,
            $audioInput ?? FFmpegArguments::videoSourceClause($source),
            $audioCut,
        );
    }

    /**
     * The filters joined into one filter chain, empty ones left out.
     *
     * @param list<string> $filters
     */
    public static function chain(array $filters): string
    {
        return implode(',', array_filter($filters, static fn (string $filter): bool => $filter !== ''));
    }

    /**
     * Opens a DVD title where it can be entered exactly before a source position, and returns that
     * input with the filters that drop what precedes the position and move the position to `$shift`
     * on the output timeline.
     *
     * The dvdvideo demuxer stamps the first keyframe it reads after a time search with the requested
     * time. libdvdnav interpolates the VOBU from the cell's block range, so a search lands exactly only
     * at the entry points the disc reader lists; a chapter entry starts the timeline at zero on the
     * chapter's first keyframe. The filters shift the timestamps because FFmpeg treats a negative
     * input offset on a demuxer with timestamp discontinuities as an inter-stream discontinuity and
     * removes it.
     *
     * @param 'trim'|'atrim' $trim
     * @param 'setpts'|'asetpts' $setpts
     * @return array{list<string>, string, float} the input options and clause, the filters that lead its chain and
     *                                            the seconds by which they move its timestamps
     */
    private static function dvdTitleOpening(VideoSourceInput $source, float $position, float $shift, string $trim, string $setpts): array
    {
        [$chapter, $search, $entryStart] = $source->entryAt($position);
        $lead = $position - $entryStart;
        $filters = $position > 0.0 && $lead >= 0.0 ? [sprintf('%s=start=%.6f', $trim, $lead)] : [];
        $delta = round($shift - $lead, 6);
        if ($delta !== 0.0) {
            $filters[] = sprintf('%s=PTS%+.6f/TB', $setpts, $delta);
        }
        $seek = $search === null ? [] : ['-ss', sprintf('%.6f', $search)];

        return [[...$seek, ...FFmpegArguments::videoSourceClause($source, $chapter)], implode(',', $filters), $delta];
    }

    /**
     * Opens a Blu-ray title at the latest entry point before a source position, with its timestamps
     * moved so that `$clock` on the title's clock plays at zero; the caller's trim drops what precedes.
     *
     * FFmpeg's bluray protocol answers a byte seek with libbluray's seek to the access unit at or before
     * the offset but records the offset it asked for, so a time seek's search over the stream reads
     * the wrong bytes at every step and can read the title many times over. Skipped initial bytes are
     * one byte seek, which an entry point's offset turns into an exact one.
     *
     * @return list<string> the input options and clause
     */
    private static function blurayTitleOpening(VideoSourceInput $source, float $position, float $clock): array
    {
        $entry = $source->blurayEntryBefore($position);

        return [
            '-itsoffset',
            sprintf('%.6f', -$clock),
            ...($entry === null ? [] : ['-skip_initial_bytes', (string) $entry['offset']]),
            ...FFmpegArguments::videoSourceClause($source),
        ];
    }
}
