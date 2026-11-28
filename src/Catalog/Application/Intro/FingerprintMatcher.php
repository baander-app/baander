<?php

declare(strict_types=1);

namespace App\Catalog\Application\Intro;

final class FingerprintMatcher
{
    public const int MINIMUM_SPAN_MS = 15_000;

    /**
     * @param list<int> $left
     * @param list<int> $right
     * @return list<array{left:int,right:int,length:int,score:float}>
     */
    public function match(array $left, array $right, float $stepMs): array
    {
        if (count($left) > 1500 || count($right) > 1500 || $stepMs <= 0) {
            throw new \InvalidArgumentException('Fingerprint comparison exceeds its window bound.');
        }
        $minimum = (int) ceil(self::MINIMUM_SPAN_MS / $stepMs);
        $index = [];
        foreach ($right as $position => $word) {
            $index[$word & 0xffff][] = $position;
        }
        $votes = [];
        foreach ($left as $position => $word) {
            $anchors = $index[$word & 0xffff] ?? [];
            if (count($anchors) > 8) {
                continue;
            }
            foreach ($anchors as $anchor) {
                $offset = $anchor - $position;
                $votes[$offset] = ($votes[$offset] ?? 0) + 1;
            }
        }
        arsort($votes);
        $matches = [];
        $leftContrast = self::localContrast($left);
        $rightContrast = self::localContrast($right);
        foreach (array_slice(array_keys($votes), 0, 24) as $offset) {
            if ($votes[$offset] < 4) {
                continue;
            }
            $first = max(0, -$offset);
            $limit = min(count($left), count($right) - $offset);
            $distances = [];
            $sum = [0];
            for ($i = $first; $i < $limit; ++$i) {
                $distances[$i] = self::distance($left[$i], $right[$i + $offset]);
                $sum[] = $sum[array_key_last($sum)] + $distances[$i];
            }
            $start = null;
            $last = 0;
            for ($i = $first; $i < $limit; ++$i) {
                $low = max($first, $i - 8);
                $high = min($limit, $i + 8);
                $aligned = ($sum[$high - $first] - $sum[$low - $first]) / ($high - $low);
                $contrast = ($leftContrast[$i] + $rightContrast[$i + $offset]) / 2;
                // Stationary noise can have similar words without sharing its waveform.
                // Require alignment to improve on each signal's own local variation.
                if ($distances[$i] <= 8 && $contrast >= 4 && $aligned <= $contrast * 0.6) {
                    $start ??= $i;
                    $last = $i;
                }
                if ($start !== null && ($i - $last > 2 || $i === $limit - 1)) {
                    $length = $last - $start + 1;
                    if ($length >= $minimum && (array_slice($left, $start, $length) |> array_unique(...) |> count(...)) >= 16) {
                        $distance = $sum[$last + 1 - $first] - $sum[$start - $first];
                        $matches[] = ['left' => $start, 'right' => $start + $offset, 'length' => $length, 'score' => 1 - $distance / ($length * 32)];
                    }
                    $start = null;
                }
            }
        }
        usort($matches, static fn (array $a, array $b): int => ($b['length'] * $b['score']) <=> ($a['length'] * $a['score']));
        return array_slice($matches, 0, 8);
    }

    /**
     * @param list<int> $words
     * @return list<float>
     */
    private static function localContrast(array $words): array
    {
        $lag = 8;
        $count = count($words);
        $sum = [0];
        for ($i = 0; $i < $count; ++$i) {
            $distance = $i + $lag < $count ? self::distance($words[$i], $words[$i + $lag]) : 0;
            $sum[] = $sum[$i] + $distance;
        }
        $contrast = [];
        for ($i = 0; $i < $count; ++$i) {
            $low = max(0, $i - $lag);
            $high = min($count, $i + $lag) - $lag;
            $contrast[] = $high > $low ? ($sum[$high] - $sum[$low]) / ($high - $low) : 0.0;
        }
        return $contrast;
    }

    private static function distance(int $left, int $right): int
    {
        $word = ($left ^ $right) & 0xffffffff;
        $count = 0;
        while ($word !== 0) {
            $word &= $word - 1;
            ++$count;
        }
        return $count;
    }
}
