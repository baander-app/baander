<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\FFmpeg;

/** What a check reads from FFmpeg's log at `level+error` and from its psnr filter's stats. */
final class FFmpegLog
{
    /**
     * The lines FFmpeg, and libraries that print their own log, such as SVT-AV1 with `Svt[error]:`,
     * mark as errors.
     *
     * @return array<int, string>
     */
    public static function errorLines(string $output): array
    {
        return preg_grep('/\[(?:error|fatal|panic)\]/', explode("\n", $output)) ?: [];
    }

    /**
     * Why a command failed: the first error line, which names the cause where the lines after it
     * report the failure spreading through FFmpeg's threads, or else the output's last three non-empty
     * lines.
     */
    public static function failureReason(string $output): string
    {
        $errors = self::errorLines($output);
        if ($errors !== []) {
            return substr(trim((string) reset($errors)), 0, 512);
        }
        $trimmed = array_map(trim(...), explode("\n", $output));
        $lines = array_filter($trimmed, static fn (string $line): bool => $line !== '');
        $tail = array_slice($lines, -3);

        return substr(implode(' | ', $tail), 0, 512);
    }

    /** @return list<float> each frame's average PSNR in the psnr filter's stats, a lossless frame's as INF */
    public static function psnrFrames(string $output): array
    {
        preg_match_all('/^n:\d+ .*?\bpsnr_avg:(inf|[0-9.]+)/m', $output, $matches);

        return array_map(static fn (string $value): float => $value === 'inf' ? INF : (float) $value, $matches[1]);
    }
}
