<?php

declare(strict_types=1);

namespace App\Catalog\Application\Intro;

final class EpisodeChapterOwnership
{
    /**
     * @param list<array{start:float,end:float,title:string}> $chapters
     * @param list<array{episodeId:string,seasonNumber:?int,episodeNumber:?int}> $episodes
     * @return list<array{episodeId:string,startMs:int,endMs:int}>
     */
    public function resolve(array $chapters, array $episodes, int $durationMs): array
    {
        if (count($episodes) < 2 || $durationMs <= 0) {
            return [];
        }
        $identities = [];
        foreach ($episodes as $episode) {
            if ($episode['seasonNumber'] === null || $episode['episodeNumber'] === null) {
                return [];
            }
            $key = $episode['seasonNumber'] . ':' . $episode['episodeNumber'];
            if (isset($identities[$key]) && $identities[$key] !== $episode['episodeId']) {
                return [];
            }
            $identities[$key] = $episode['episodeId'];
        }

        $headings = [];
        foreach ($chapters as $chapter) {
            if (preg_match('/^S([0-9]{1,3})E([0-9]{1,4})$/iD', trim($chapter['title']), $match) !== 1) {
                continue;
            }
            $key = (int) $match[1] . ':' . (int) $match[2];
            if (!isset($identities[$key]) || isset($headings[$key])) {
                return [];
            }
            if (!is_finite($chapter['start']) || !is_finite($chapter['end'])) {
                return [];
            }
            $start = (int) round($chapter['start'] * 1000);
            $end = (int) round($chapter['end'] * 1000);
            if ($start < 0 || $start >= $end || $end > $durationMs) {
                return [];
            }
            $headings[$key] = ['episodeId' => $identities[$key], 'startMs' => $start];
        }
        if (count($headings) !== count($identities)) {
            return [];
        }
        $headings = array_values($headings);
        usort($headings, static fn(array $a, array $b): int => $a['startMs'] <=> $b['startMs']);
        $ranges = [];
        foreach ($headings as $index => $heading) {
            $end = $headings[$index + 1]['startMs'] ?? $durationMs;
            if ($heading['startMs'] >= $end) {
                return [];
            }
            $ranges[] = [...$heading, 'endMs' => $end];
        }
        return $ranges;
    }
}
