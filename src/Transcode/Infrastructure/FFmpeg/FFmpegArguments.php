<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\FFmpeg;

use App\Transcode\Domain\ValueObject\EncoderProfile;

/** Converts trusted domain codec options into literal arguments. */
final class FFmpegArguments
{
    /** @return list<string> */
    public static function subtitleExtraction(string $sourcePath, int $streamIndex, string $outputPath, ?float $sourceTimestampOrigin = null, string $ffmpegPath = '/usr/bin/ffmpeg'): array
    {
        if ($streamIndex < 0 || ($sourceTimestampOrigin !== null && (!is_finite($sourceTimestampOrigin) || $sourceTimestampOrigin < 0.0))) {
            throw new \InvalidArgumentException('Invalid subtitle stream index or source timestamp origin.');
        }
        // FFmpeg's input dump prints every tag at the default level; errors are all a caller reads.
        $arguments = [$ffmpegPath, '-nostdin', '-loglevel', 'error', '-nostats', '-y', '-threads', '2'];
        if ($sourceTimestampOrigin !== null) {
            array_push($arguments, '-copyts', '-itsoffset', sprintf('%.6f', -$sourceTimestampOrigin));
        }
        array_push($arguments, ...self::inputClause($sourcePath, FFmpegInputKind::LibraryVideo));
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
        $whitelist = $kind->formatWhitelist();
        if ($whitelist === null) {
            return ['-f', 'lavfi', '-i', $input];
        }
        // The list names its cells by absolute path, which the concat demuxer's safe mode refuses.
        $forced = $kind === FFmpegInputKind::DiscMenuCells ? ['-f', 'concat', '-safe', '0'] : [];

        return [...$forced, '-format_whitelist', $whitelist, '-protocol_whitelist', 'file', '-i', $input];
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
