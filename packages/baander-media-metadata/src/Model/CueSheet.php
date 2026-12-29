<?php

declare(strict_types=1);

namespace Baander\MediaMetadata\Model;

/** Reads the chapters of an audio file from the text of the cue sheet beside it. */
final class CueSheet
{
    private const int FRAMES_PER_SECOND = 75;

    /**
     * One chapter for each track, the last one to the end of the file. A sheet for several files has none: its times
     * count within each file, and it does not say which one is meant.
     *
     * @return list<Chapter>
     */
    public static function chapters(string $sheet, float $length): array
    {
        $text = mb_check_encoding($sheet, 'UTF-8') ? $sheet : mb_convert_encoding($sheet, 'UTF-8', 'Windows-1252');
        if (preg_match_all('/^\s*FILE\s/mi', $text) > 1) {
            return [];
        }

        $tracks = [];
        foreach (array_slice(preg_split('/^\s*TRACK\s/mi', $text) ?: [], 1) as $track) {
            if (preg_match('/^\s*INDEX\s+01\s+(\d+):(\d{1,2}):(\d{1,2})\s*$/mi', $track, $index) === 1) {
                $title = preg_match('/^\s*TITLE\s+(?|"(.*)"|(.*?))\s*$/mi', $track, $match) === 1 ? $match[1] : '';
                $tracks[] = [trim($title), (int) $index[1] * 60 + (int) $index[2] + (int) $index[3] / self::FRAMES_PER_SECOND];
            }
        }

        return Chapter::fromBeginnings($tracks) |> (static fn (array $chapters): array => Chapter::within($chapters, $length));
    }
}
