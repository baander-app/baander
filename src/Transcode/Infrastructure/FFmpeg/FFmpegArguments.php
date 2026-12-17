<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\FFmpeg;

use App\Shared\Domain\ValueObject\DiscFormat;
use App\Transcode\Domain\ValueObject\EncoderProfile;

/** Converts trusted domain codec options into literal arguments. */
final class FFmpegArguments
{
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
        array_push($arguments, '-map', '0:' . $streamIndex, '-vn', '-an', '-c:s', 'webvtt', '-f', 'webvtt', $outputPath);
        return $arguments;
    }

    /** @return list<string> */
    public static function subtitleAssetExtraction(
        string $sourcePath,
        ?int $streamIndex,
        string $outputPath,
        string $format,
        string $codec,
        bool $sidecar,
        ?float $sourceTimestampOrigin = null,
        string $ffmpegPath = '/usr/bin/ffmpeg',
    ): array {
        if (!in_array($format, ['vtt', 'ass', 'font'], true)
            || (!$sidecar && ($streamIndex === null || $streamIndex < 0))) {
            throw new \InvalidArgumentException('Invalid subtitle asset extraction.');
        }
        $arguments = [$ffmpegPath, '-nostdin', '-loglevel', 'error', '-nostats', '-y', '-threads', '1'];
        if ($format === 'font') {
            array_push($arguments, '-dump_attachment:' . $streamIndex, $outputPath);
            array_push($arguments, ...self::inputClause($sourcePath, FFmpegInputKind::LibraryVideo));
            // A null video output allows the attachment demuxer to finish without decoding the movie.
            array_push($arguments, '-t', '0', '-map', '0:v:0?', '-c', 'copy', '-f', 'null', '-');
            return $arguments;
        }
        if (!$sidecar && $sourceTimestampOrigin !== null) {
            if (!is_finite($sourceTimestampOrigin) || $sourceTimestampOrigin < 0.0) {
                throw new \InvalidArgumentException('Invalid subtitle timestamp origin.');
            }
            array_push($arguments, '-copyts', '-itsoffset', sprintf('%.6f', -$sourceTimestampOrigin));
        }
        if ($sidecar) {
            $demuxer = match ($codec) {
                'srt', 'subrip' => 'srt',
                'ssa', 'ass' => 'ass',
                'webvtt' => 'webvtt',
                default => throw new \InvalidArgumentException('Unsupported sidecar codec.'),
            };
            array_push($arguments, '-format_whitelist', $demuxer, '-protocol_whitelist', 'file', '-f', $demuxer, '-i', $sourcePath);
        } else {
            array_push($arguments, ...self::inputClause($sourcePath, FFmpegInputKind::LibraryVideo));
        }
        $outputCodec = $format === 'ass' ? 'ass' : 'webvtt';
        array_push(
            $arguments,
            '-map',
            $sidecar ? '0:s:0' : '0:' . $streamIndex,
            '-vn',
            '-an',
            '-c:s',
            $outputCodec,
            '-fs',
            '16777216',
            '-f',
            $outputCodec,
            $outputPath,
        );
        return $arguments;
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

        // A disc menu's list names its cells by absolute path, which the concat demuxer's safe mode
        // refuses; a download's list names its chunks relative to itself. The image file demuxer
        // reads one picture and takes its codec from the file's extension.
        $options = match ($kind) {
            FFmpegInputKind::DiscMenuCells, FFmpegInputKind::DiscMenuTransportCells => ['-f', 'concat', '-safe', '0'],
            FFmpegInputKind::DownloadChunkList => ['-f', 'concat'],
            FFmpegInputKind::DownloadMetadata => ['-f', 'ffmetadata'],
            FFmpegInputKind::DownloadCover => ['-f', 'image2'],
            default => [],
        };

        return $kind->formatWhitelist() === null
            ? ['-f', 'lavfi', '-i', $input]
            : self::whitelistedInput($kind, $options, $input);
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
        if ($profile->isHardware()) {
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
