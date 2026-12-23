<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\FFmpeg\Download;

/**
 * Moves a WebVTT file's cues from the source's clock to a download's timeline, for its `mov_text` track.
 *
 * FFmpeg's mov muxer keeps a cue that starts before the video at a negative time and stretches its
 * end, and lets the track outlast the video, so cues are cut to the video. A `mov_text` track shows
 * one sample at a time, which would end a cue where the next one starts: where cues overlap, each
 * stretch becomes one cue with the text of all of them. Cue settings, styles, regions and notes have
 * no `mov_text` form and are left out.
 */
final class DownloadCues
{
    private const string TIMING = '/^(?:(\d+):)?(\d{2}):(\d{2})\.(\d{3})[ \t]+-->[ \t]+(?:(\d+):)?(\d{2}):(\d{2})\.(\d{3})(?:[ \t]|$)/';

    /**
     * @param float $start where the video starts on the file's clock, in seconds
     * @param float $duration the video's duration in seconds
     */
    public static function cut(string $webVtt, float $start, float $duration): string
    {
        $cues = self::cues($webVtt, (int) round($start * 1000), (int) round($duration * 1000));
        usort($cues, static fn (array $left, array $right): int => $left['start'] <=> $right['start']);
        $bounds = array_unique([...array_column($cues, 'start'), ...array_column($cues, 'end')]);
        sort($bounds);
        $output = '';
        $shown = [];
        $next = 0;
        foreach ($bounds as $position => $time) {
            $shown = array_filter($shown, static fn (array $cue): bool => $cue['end'] > $time);
            for (; isset($cues[$next]) && $cues[$next]['start'] === $time; $next++) {
                $shown[] = $cues[$next];
            }
            if ($shown !== []) {
                $text = array_column($shown, 'text') |> array_unique(...) |> (static fn (array $lines): string => implode("\n", $lines));
                $output .= sprintf("\n%s --> %s\n%s\n", self::timestamp($time), self::timestamp($bounds[$position + 1]), $text);
            }
        }

        return "WEBVTT\n" . $output;
    }

    /** @return list<array{start: int, end: int, text: string}> the cues inside the video, in milliseconds from its start */
    private static function cues(string $webVtt, int $start, int $duration): array
    {
        $cues = [];
        foreach (preg_split('/\n{2,}/', str_replace(["\r\n", "\r"], "\n", $webVtt)) ?: [] as $block) {
            $lines = explode("\n", trim($block, "\n"));
            // A cue may carry an identifier before its timing line.
            $timing = array_find_key(array_slice($lines, 0, 2), static fn (string $line): bool => preg_match(self::TIMING, $line) === 1);
            if ($timing === null) {
                continue;
            }
            preg_match(self::TIMING, $lines[$timing], $match);
            $from = max(0, self::milliseconds($match[1], $match[2], $match[3], $match[4]) - $start);
            $to = min($duration, self::milliseconds($match[5], $match[6], $match[7], $match[8]) - $start);
            $text = array_slice($lines, $timing + 1) |> (static fn (array $payload): string => implode("\n", $payload)) |> trim(...);
            if ($from < $to && $text !== '') {
                $cues[] = ['start' => $from, 'end' => $to, 'text' => $text];
            }
        }

        return $cues;
    }

    private static function milliseconds(string $hours, string $minutes, string $seconds, string $fraction): int
    {
        return (((int) $hours * 60 + (int) $minutes) * 60 + (int) $seconds) * 1000 + (int) $fraction;
    }

    private static function timestamp(int $milliseconds): string
    {
        return sprintf('%02d:%02d:%02d.%03d', intdiv($milliseconds, 3_600_000), intdiv($milliseconds, 60_000) % 60, intdiv($milliseconds, 1000) % 60, $milliseconds % 1000);
    }
}
