<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\FFmpeg;

/** Writes subtitle streams of a Matroska film from the blocks its index lists, without reading the film whole. */
final class ListedSubtitleExtraction
{
    private const int MAX_TEXT_BYTES = 16 * 1024 * 1024;

    private const int MAX_IMAGE_BYTES = 512 * 1024 * 1024;

    /**
     * @param list<array{streamIndex: int, format: string, path: string}> $outputs each with the format `vtt`, `ass` or `copy`
     * @param float $start the source time the subtitles count from
     * @param \Closure(): bool $continue asked while the film is read and FFmpeg runs; false stops them
     *
     * @return bool whether every output was written; for false, the outputs that were not are not there, and
     *              the film has to be read whole for them
     */
    public static function extract(string $film, array $outputs, float $start, string $ffmpegPath, int $timeoutSeconds, \Closure $continue): bool
    {
        if ($outputs === []) {
            return true;
        }
        $excerpt = $outputs[0]['path'] . '.input';
        // A killed run leaves both, and its outputs may hold a part of their cues.
        array_map(static fn (string $left): bool => @unlink($left), [$excerpt, ...array_column($outputs, 'path')]);
        $limit = array_sum(array_map(static fn (array $output): int => $output['format'] === 'copy' ? self::MAX_IMAGE_BYTES : self::MAX_TEXT_BYTES, $outputs));
        try {
            $streams = MatroskaSubtitleExcerpt::write($film, array_column($outputs, 'streamIndex'), $excerpt, $limit, $continue);
            $listed = array_values(array_filter($outputs, static fn (array $output): bool => in_array($output['streamIndex'], $streams, true)));
            if ($listed === []) {
                return false;
            }
            $command = FFmpegArguments::subtitleAssetsExtraction(VideoSourceInput::file((string) realpath($excerpt)), $listed, $start, $ffmpegPath);
            $succeeded = ProcessExecutor::exec($command, $timeoutSeconds, $continue)['code'] === 0;
            foreach ($listed as $output) {
                if (!$succeeded || !self::holdsCue($output['path'], $output['format'])) {
                    @unlink($output['path']);
                }
            }

            return array_all($outputs, static fn (array $output): bool => is_file($output['path']));
        } finally {
            @unlink($excerpt);
        }
    }

    /** False for a text stream FFmpeg numbers otherwise than the excerpt did: the excerpt then holds another one's blocks. */
    private static function holdsCue(string $path, string $format): bool
    {
        return $format === 'copy' || str_contains((string) @file_get_contents($path), $format === 'ass' ? "\nDialogue:" : ' --> ');
    }
}
