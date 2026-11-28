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
        foreach (array_slice(array_keys($votes), 0, 24) as $offset) {
            if ($votes[$offset] < 4) {
                continue;
            }
            $start = null;
            $last = 0;
            $distance = 0;
            for ($i = max(0, -$offset); $i < min(count($left), count($right) - $offset); ++$i) {
                $difference = self::distance($left[$i], $right[$i + $offset]);
                if ($difference <= 8) {
                    $start ??= $i;
                    $last = $i;
                    $distance += $difference;
                }
                if ($start !== null && ($i - $last > 2 || $i === min(count($left), count($right) - $offset) - 1)) {
                    $length = $last - $start + 1;
                    if ($length >= $minimum && (array_slice($left, $start, $length) |> array_unique(...) |> count(...)) >= 16) {
                        $matches[] = ['left' => $start, 'right' => $start + $offset, 'length' => $length, 'score' => 1 - $distance / ($length * 32)];
                    }
                    $start = null;
                    $distance = 0;
                }
            }
        }
        usort($matches, static fn (array $a, array $b): int => ($b['length'] * $b['score']) <=> ($a['length'] * $a['score']));
        return array_slice($matches, 0, 8);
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
