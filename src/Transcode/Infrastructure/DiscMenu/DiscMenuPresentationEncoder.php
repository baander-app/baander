<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\DiscMenu;

use App\Transcode\Application\DTO\DiscMenu\DiscMenuPresentation;
use App\Transcode\Infrastructure\FFmpeg\FFmpegArguments;
use App\Transcode\Infrastructure\FFmpeg\FFmpegInputKind;
use App\Transcode\Infrastructure\FFmpeg\ProcessExecutor;

/**
 * Encodes the cells of one menu presentation as H.264 and AAC in a progressive MP4. The concat
 * demuxer joins the cells and offsets each cell's own timestamps to follow the previous one. DVD
 * cells are program streams and Blu-ray play items transport streams. Menus can be interlaced
 * and DVD menus have non-square pixels, so the encode deinterlaces interlaced frames and scales
 * to square pixels at the display aspect.
 */
final readonly class DiscMenuPresentationEncoder implements DiscMenuPresentationEncoderInterface
{
    private const int TIMEOUT_SECONDS = 600;

    public function __construct(private string $ffmpegPath = '/usr/bin/ffmpeg')
    {
    }

    public function encode(
        DiscMenuPresentation $presentation,
        array $cellPaths,
        string $listPath,
        string $outputPath,
        callable $continue,
        bool $transport = false,
    ): bool {
        $partial = $outputPath . '.part';
        $stopped = false;
        try {
            if (file_put_contents($listPath, self::concatList($cellPaths)) === false) {
                throw new DiscMenuFailure('A disc menu video could not be prepared.', 'The cell list could not be written.');
            }
            $result = ProcessExecutor::exec(
                $this->arguments($presentation, $listPath, $partial, $transport),
                self::TIMEOUT_SECONDS,
                static function () use ($continue, &$stopped): bool {
                    $stopped = !$continue();

                    return !$stopped;
                },
            );
            if ($stopped) {
                return false;
            }
            clearstatcache(true, $partial);
            if ($result['code'] !== 0 || !is_file($partial) || filesize($partial) === 0) {
                throw new DiscMenuFailure(
                    'A disc menu video could not be prepared.',
                    sprintf('FFmpeg exited with code %d: %s', $result['code'], substr(trim($result['error']), -2000)),
                );
            }
            if (!rename($partial, $outputPath)) {
                throw new DiscMenuFailure('A disc menu video could not be prepared.', 'The encoded presentation could not be published.');
            }

            return true;
        } finally {
            if (is_file($partial)) {
                @unlink($partial);
            }
            @unlink($listPath);
        }
    }

    /** @return list<string> */
    public function arguments(DiscMenuPresentation $presentation, string $listPath, string $outputPath, bool $transport = false): array
    {
        $filters = sprintf(
            'yadif=deint=interlaced,scale=%d:%d,setsar=1',
            self::displayWidth($presentation),
            $presentation->height,
        );

        return [
            $this->ffmpegPath,
            '-nostdin',
            '-hide_banner',
            '-nostats',
            '-loglevel', 'error',
            '-y',
            '-threads', '2',
            '-filter_threads', '1',
            '-filter_complex_threads', '1',
            ...FFmpegArguments::inputClause($listPath, $transport ? FFmpegInputKind::DiscMenuTransportCells : FFmpegInputKind::DiscMenuCells),
            '-map', '0:v:0',
            '-map', '0:a:0?',
            '-vf', $filters,
            '-c:v', 'libx264',
            '-preset', 'veryfast',
            '-crf', '20',
            '-pix_fmt', 'yuv420p',
            '-threads:v', '2',
            '-c:a', 'aac',
            '-ac', '2',
            '-b:a', '192k',
            '-threads:a', '1',
            '-movflags', '+faststart',
            '-f', 'mp4',
            $outputPath,
        ];
    }

    /** The square-pixel width that shows the coded height at the display aspect, rounded to even. */
    private static function displayWidth(DiscMenuPresentation $presentation): int
    {
        [$horizontal, $vertical] = $presentation->aspect === '16:9' ? [16, 9] : [4, 3];

        return 2 * (int) round($presentation->height * $horizontal / $vertical / 2);
    }

    /** @param list<string> $cellPaths */
    private static function concatList(array $cellPaths): string
    {
        $quote = static fn (string $path): string => "'" . str_replace("'", "'\\''", $path) . "'";
        $files = array_map(static fn (string $path): string => 'file ' . $quote($path) . "\n", $cellPaths);

        return "ffconcat version 1.0\n" . implode('', $files);
    }
}
