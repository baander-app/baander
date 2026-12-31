<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\FFmpeg;

use App\Shared\Domain\ValueObject\DiscFormat;
use App\Transcode\Domain\ValueObject\EncoderProfile;

/** Converts trusted domain codec options into literal arguments. */
final class FFmpegArguments
{
    /**
     * Leaves out the text cues that end before the source starts and cuts the ones it starts in. A
     * WebVTT file would otherwise move every cue by the first one's lead, and an ASS script would get
     * a negative time.
     */
    private const array CUES_FROM_THE_START = [
        '-bsf:s',
        "noise=amount=0:drop='lt(pts,0)*lte(pts+duration,0)',setts=pts='max(PTS,0)':dts='max(DTS,0)':duration='DURATION+min(PTS,0)'",
    ];

    /** @return list<string> */
    public static function subtitleExtraction(VideoSourceInput $source, int $streamIndex, string $outputPath, ?float $sourceTimestampOrigin = null, string $ffmpegPath = '/usr/bin/ffmpeg'): array
    {
        if ($streamIndex < 0 || ($sourceTimestampOrigin !== null && (!is_finite($sourceTimestampOrigin) || $sourceTimestampOrigin < 0.0))) {
            throw new \InvalidArgumentException('Invalid subtitle stream index or source timestamp origin.');
        }
        // FFmpeg's input dump prints every tag at the default level; errors are all a caller reads.
        $arguments = [$ffmpegPath, '-nostdin', '-loglevel', 'error', '-nostats', '-y', '-threads', '2'];
        if ($sourceTimestampOrigin !== null) {
            array_push($arguments, '-copyts', '-itsoffset', sprintf('%.6f', -$sourceTimestampOrigin));
        }
        array_push($arguments, ...self::videoSourceClause($source));

        return [...$arguments, '-map', '0:' . $streamIndex, '-vn', '-an', '-c:s', 'webvtt', ...self::CUES_FROM_THE_START, '-f', 'webvtt', $outputPath];
    }

    /**
     * @param list<array{streamIndex: int, format: string, path: string}> $alongside other streams of a video to write in the same reading
     * @return list<string>
     */
    public static function subtitleAssetExtraction(
        string $sourcePath,
        ?int $streamIndex,
        string $outputPath,
        string $format,
        string $codec,
        bool $sidecar,
        ?float $sourceTimestampOrigin = null,
        string $ffmpegPath = '/usr/bin/ffmpeg',
        array $alongside = [],
    ): array {
        if (!in_array($format, ['vtt', 'ass', 'font'], true)
            || (!$sidecar && ($streamIndex === null || $streamIndex < 0))) {
            throw new \InvalidArgumentException('Invalid subtitle asset extraction.');
        }
        if (!$sidecar || $format === 'font') {
            return self::subtitleAssetsExtraction(
                VideoSourceInput::file($sourcePath),
                [['streamIndex' => (int) $streamIndex, 'format' => $format, 'path' => $outputPath], ...$alongside],
                $sourceTimestampOrigin,
                $ffmpegPath,
            );
        }
        $demuxer = match ($codec) {
            'srt', 'subrip' => 'srt',
            'ssa', 'ass' => 'ass',
            'webvtt' => 'webvtt',
            default => throw new \InvalidArgumentException('Unsupported sidecar codec.'),
        };

        return [
            $ffmpegPath, '-nostdin', '-loglevel', 'error', '-nostats', '-y', '-threads', '1',
            '-format_whitelist', $demuxer, '-protocol_whitelist', 'file', '-f', $demuxer, '-i', $sourcePath,
            ...self::subtitleAssetOutput('0:s:0', $format, $outputPath),
        ];
    }

    /**
     * One pass over a video that writes subtitle streams and attached fonts to files: a text stream as
     * WebVTT or ASS, an image stream copied into Matroska, on the source's timeline.
     *
     * @param non-empty-list<array{streamIndex: int, format: string, path: string}> $assets each with the format
     *        `vtt`, `ass`, `font` or `copy`
     * @param ?float $sourceTimestampOrigin the source time the subtitles count from; null for the first
     *        timestamp FFmpeg finds, which may lie before zero
     * @return non-empty-list<string>
     */
    public static function subtitleAssetsExtraction(VideoSourceInput $source, array $assets, ?float $sourceTimestampOrigin = null, string $ffmpegPath = '/usr/bin/ffmpeg'): array
    {
        $fonts = array_filter($assets, static fn(array $asset): bool => $asset['format'] === 'font');
        $streams = array_diff_key($assets, $fonts);
        $arguments = [$ffmpegPath, '-nostdin', '-loglevel', 'error', '-nostats', '-y', '-threads', '1'];
        foreach ($fonts as $font) {
            array_push($arguments, '-dump_attachment:' . $font['streamIndex'], $font['path']);
        }
        if ($streams !== [] && $sourceTimestampOrigin !== null) {
            if (!is_finite($sourceTimestampOrigin)) {
                throw new \InvalidArgumentException('Invalid subtitle timestamp origin.');
            }
            array_push($arguments, '-copyts', '-itsoffset', sprintf('%.6f', -$sourceTimestampOrigin));
        }
        array_push($arguments, ...self::videoSourceClause($source));
        foreach ($streams as $stream) {
            array_push($arguments, ...self::subtitleAssetOutput('0:' . $stream['streamIndex'], $stream['format'], $stream['path']));
        }
        if ($streams === []) {
            // A null video output allows the attachment demuxer to finish without decoding the movie.
            array_push($arguments, '-t', '0', '-map', '0:v:0?', '-c', 'copy', '-f', 'null', '-');
        }

        return $arguments;
    }

    /** @return list<string> */
    private static function subtitleAssetOutput(string $stream, string $format, string $path): array
    {
        $codec = $format === 'ass' ? 'ass' : 'webvtt';

        return ['-map', $stream, '-vn', '-an', '-c:s', ...($format === 'copy'
            // Matroska would otherwise move every cue when the first one starts before the video.
            ? ['copy', '-avoid_negative_ts', 'disabled', '-f', 'matroska']
            : [$codec, ...self::CUES_FROM_THE_START, '-fs', '16777216', '-f', $codec]), $path];
    }

    /**
     * The options that open one input, ending with its `-i`. FFmpeg checks the format
     * whitelist against the demuxer it probed and hands the list to every nested
     * demuxer, so a manifest or playlist that names another file is refused before
     * that file is opened. Every input path is a local file.
     *
     * @return list<string>
     */
    public static function inputClause(string $input, FFmpegInputKind $kind): array
    {
        if ($kind === FFmpegInputKind::DvdTitle || $kind === FFmpegInputKind::BlurayPlaylist) {
            throw new \InvalidArgumentException('A disc title opens through videoSourceClause(), which selects the title.');
        }
        if ($kind === FFmpegInputKind::ComicPage) {
            throw new \InvalidArgumentException('The page of a comic opens through comicPageClause(), which names its demuxer.');
        }

        // A disc menu's list names its cells by absolute path, which the concat demuxer's safe mode
        // refuses; a download's list names its chunks relative to itself. The image file demuxer
        // takes the codec from the extension of the picture, or of the numbered pictures.
        $options = match ($kind) {
            FFmpegInputKind::DiscMenuCells, FFmpegInputKind::DiscMenuTransportCells => ['-f', 'concat', '-safe', '0'],
            FFmpegInputKind::DownloadChunkList => ['-f', 'concat'],
            FFmpegInputKind::DownloadMetadata => ['-f', 'ffmetadata'],
            FFmpegInputKind::DownloadCover, FFmpegInputKind::TimelinePreviewPictures => ['-f', 'image2'],
            default => [],
        };

        return $kind->formatWhitelist() === null
            ? ['-f', 'lavfi', '-i', $input]
            : self::whitelistedInput($kind, $options, $input);
    }

    /**
     * The options that open the page of a comic. The demuxer is the one that belongs to the signature of
     * the picture, and no other may open it, whatever the picture poses as.
     *
     * @return list<string>
     */
    public static function comicPageClause(string $input, string $demuxer): array
    {
        if (!in_array($demuxer, explode(',', (string) FFmpegInputKind::ComicPage->formatWhitelist()), true)) {
            throw new \InvalidArgumentException('Unsupported picture of a page.');
        }

        return ['-format_whitelist', $demuxer, '-protocol_whitelist', FFmpegInputKind::ComicPage->protocolWhitelist(), '-f', $demuxer, '-i', $input];
    }

    /**
     * The options that open a library video source. A DVD title forces the `dvdvideo` demuxer and
     * names the title, and a later entry chapter starts the title's timeline at zero on that
     * chapter's first frame; a Blu-ray playlist opens a `bluray:` URL, and FFmpeg hands the
     * unconsumed `playlist` option to that protocol when it opens the URL.
     *
     * @return list<string>
     */
    public static function videoSourceClause(VideoSourceInput $source, int $chapter = 1): array
    {
        $title = $source->discTitle;
        if ($chapter < 1 || ($chapter > 1 && $title?->format !== DiscFormat::Dvd)) {
            throw new \InvalidArgumentException('Only a DVD title opens at a chapter.');
        }
        if ($title === null) {
            return self::inputClause($source->path, FFmpegInputKind::LibraryVideo);
        }

        return match ($title->format) {
            DiscFormat::Dvd => self::whitelistedInput(
                FFmpegInputKind::DvdTitle,
                ['-f', 'dvdvideo', '-title', (string) $title->number, ...($chapter > 1 ? ['-chapter_start', (string) $chapter] : [])],
                $source->path,
            ),
            DiscFormat::Bluray => self::whitelistedInput(
                FFmpegInputKind::BlurayPlaylist,
                ['-playlist', (string) $title->number],
                'bluray:' . $source->path,
            ),
        };
    }

    /**
     * @param list<string> $options the input options between the whitelists and `-i`
     * @return list<string>
     */
    private static function whitelistedInput(FFmpegInputKind $kind, array $options, string $input): array
    {
        return [
            '-format_whitelist',
            (string) $kind->formatWhitelist(),
            '-protocol_whitelist',
            $kind->protocolWhitelist(),
            ...$options,
            '-i',
            $input,
        ];
    }

    /** @return list<string> */
    public static function flags(string $flags): array
    {
        preg_match_all('/"[^"]*"|\S+/', $flags, $matches);
        return array_map(static fn(string $token): string => $token[0] === '"' ? substr($token, 1, -1) : $token, $matches[0]);
    }

    /** @return list<string> */
    public static function input(EncoderProfile $profile): array
    {
        $arguments = [];
        if ($profile->isHardware() && $profile->hwaccelMethod !== '') {
            array_push($arguments, '-hwaccel', $profile->hwaccelMethod);
            if ($profile->hwaccelDevice !== '') {
                array_push($arguments, '-hwaccel_device', $profile->hwaccelDevice);
            }
            if ($profile->hwaccelOutputFormat !== '') {
                array_push($arguments, '-hwaccel_output_format', $profile->hwaccelOutputFormat);
            }
        }
        if ($profile->decoder !== '') {
            array_push($arguments, '-c:v', $profile->decoder);
        }
        return $arguments;
    }
}
