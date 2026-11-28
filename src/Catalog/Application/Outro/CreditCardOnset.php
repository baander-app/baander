<?php

declare(strict_types=1);

namespace App\Catalog\Application\Outro;

final class CreditCardOnset
{
    /** @param list<OutroFrame> $frames */
    public function find(array $frames, bool $chapterReference, ?OutroFrame $referenceFrame = null): ?int
    {
        $start = null;
        $previousClear = false;
        foreach ($frames as $frame) {
            $isCard = $this->isCard($frame, 2)
                || ($chapterReference && $referenceFrame !== null && $this->isCard($frame, 1) && self::sameTitleCard($frame, $referenceFrame));
            if (!$isCard) {
                $start = null;
                $previousClear = true;
                continue;
            }
            if (!$previousClear) {
                continue;
            }
            $start ??= $frame->positionMs;
            if ($frame->positionMs - $start >= 1500) {
                return $start;
            }
        }

        return null;
    }

    private static function sameTitleCard(OutroFrame $frame, OutroFrame $reference): bool
    {
        if (strlen($reference->pixels) !== 57_600) {
            return false;
        }
        $intersection = 0;
        $union = 0;
        for ($index = 0; $index < 57_600; ++$index) {
            $left = ord($frame->pixels[$index]) > 150;
            $right = ord($reference->pixels[$index]) > 150;
            if ($left || $right) {
                ++$union;
            }
            if ($left && $right) {
                ++$intersection;
            }
        }

        return $union > 0 && $intersection / $union >= 0.6;
    }

    private function isCard(OutroFrame $frame, int $minimumLines): bool
    {
        if ($frame->width !== 320 || $frame->height !== 180 || strlen($frame->pixels) !== 57_600) {
            return false;
        }
        $dark = 0;
        $light = 0;
        $rows = [];
        $widestTextRow = 0;
        $outside = 0;
        for ($y = 0; $y < 180; ++$y) {
            $first = 320;
            $last = -1;
            $count = 0;
            $runs = 0;
            $wasLight = false;
            for ($x = 0; $x < 320; ++$x) {
                $pixel = ord($frame->pixels[$y * 320 + $x]);
                if ($pixel < 60) {
                    ++$dark;
                }
                if ($pixel > 150) {
                    if (!$wasLight) {
                        ++$runs;
                    }
                    ++$light;
                    if ($x < 12 || $x > 307 || $y < 20 || $y > 170) {
                        ++$outside;
                    }
                    $first = min($first, $x);
                    $last = max($last, $x);
                    ++$count;
                }
                $wasLight = $pixel > 150;
            }
            if ($count >= 5 && $runs >= 4 && $last - $first >= 20 && abs(($first + $last) / 2 - 160) < 60) {
                $rows[] = $y;
                $widestTextRow = max($widestTextRow, $last - $first + 1);
            }
        }
        if ($dark < 51_840 || $light < 100 || $light > 8_640 || $outside > $light * 0.05) {
            return false;
        }
        $lines = $this->lineBands($rows);
        if (count($lines) < $minimumLines || count($lines) > 9) {
            return false;
        }

        // Compact one- or two-line logos need an independent chapter reference.
        if ($minimumLines > 1 && count($lines) < 3 && $widestTextRow < $frame->width / 4) {
            return false;
        }

        return ($lines[0]['start'] + $lines[array_key_last($lines)]['end']) / 2 < 125;
    }

    /** @param list<int> $rows
     * @return list<array{start:int,end:int}>
     */
    private function lineBands(array $rows): array
    {
        $lines = [];
        foreach ($rows as $row) {
            $index = array_key_last($lines);
            if ($index === null || $row > $lines[$index]['end'] + 3) {
                $lines[] = ['start' => $row, 'end' => $row];
            } else {
                $lines[$index]['end'] = $row;
            }
        }
        return array_values(array_filter($lines, static fn (array $line): bool => $line['end'] - $line['start'] >= 2 && $line['end'] - $line['start'] <= 24));
    }
}
