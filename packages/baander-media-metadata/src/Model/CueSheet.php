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

        $list = new ChapterList();
        $at = self::nextTrack($text, 0);
        while ($at !== null) {
            $next = self::nextTrack($text, $at);
            $track = substr($text, $at, ($next ?? strlen($text)) - $at);
            if (preg_match('/^\s*INDEX\s+01\s+(\d+):(\d{1,2}):(\d{1,2})\s*$/mi', $track, $index) === 1) {
                $title = preg_match('/^\s*TITLE\s+(?|"(.*)"|(.*?))\s*$/mi', $track, $match) === 1 ? $match[1] : '';
                if (!$list->add(trim($title), (float) $index[1] * 60 + (int) $index[2] + (int) $index[3] / self::FRAMES_PER_SECOND)) {
                    break;
                }
            }
            $at = $next;
        }

        return Chapter::within($list->chapters(), $length);
    }

    /** The place behind the next `TRACK`. */
    private static function nextTrack(string $text, int $from): ?int
    {
        return preg_match('/^\s*TRACK\s/mi', $text, $match, PREG_OFFSET_CAPTURE, $from) === 1 ? $match[0][1] + strlen($match[0][0]) : null;
    }
}
