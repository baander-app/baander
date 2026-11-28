<?php

declare(strict_types=1);

namespace App\Catalog\Application\Intro;

final readonly class IntroDetector
{
    public const string VERSION = 'intro-chromaprint-v2';
    public const int WINDOW_MS = 180_000;
    public const int WINDOW_STEP_MS = 60_000;

    public function __construct(
        private IntroAudioExtractorInterface $extractor,
        private FingerprintMatcher $matcher = new FingerprintMatcher(),
    ) {
    }

    /**
     * @param list<array<string,mixed>> $sources
     * @param array<string,mixed> $state
     * @return array<string,mixed>
     */
    public function retryFailures(array $sources, array $state): array
    {
        $retry = [];
        foreach ($sources as $index => $source) {
            if (isset($state['failures'][$source['linkId']])) {
                $retry[] = $index;
            }
        }
        if ($retry === []) {
            return $state;
        }
        $state['windows'] = array_values(array_filter(
            $state['windows'],
            static fn (array $window): bool => !in_array($window['source'], $retry, true),
        ));
        $state['retrySources'] = $retry;
        $state['source'] = min($retry);
        $state['offset'] = 0;
        $state['left'] = 0;
        $state['right'] = 1;
        foreach ($retry as $index) {
            unset($state['candidates'][$sources[$index]['linkId']], $state['ambiguous'][$sources[$index]['linkId']]);
        }
        $state['failures'] = [];
        unset($state['pairCandidates'], $state['pairCursor']);
        return $state;
    }

    /**
     * @param list<array{linkId:string,episodeId:string,fileId:string,fileHash:string,path:string,durationMs:int,audioStreamIndex:?int,sourceTimestampOrigin:float,chapters:list<array{start:float,end:float,title:string}>,ownershipRequired?:bool,ownershipRanges?:list<array{episodeId:string,startMs:int,endMs:int}>}> $sources
     * @param array<string, mixed> $state
     * @param null|callable():bool $continue
     * @param null|callable(array<string,mixed>):list<int> $loadWords
     * @return array{state:array<string,mixed>,complete:bool,results:array<string, array{source:string,startMs:int,endMs:int}|null>}
     */
    public function advance(array $sources, array $state = [], ?callable $continue = null, ?callable $loadWords = null): array
    {
        if ($state === []) {
            $chapters = [];
            foreach ($sources as $source) {
                $chapters[$source['linkId']] = self::chapter($source, $sources);
            }
            if (!in_array(null, $chapters, true)) {
                return ['state' => ['version' => self::VERSION, 'failures' => []], 'complete' => true, 'results' => $chapters];
            }
            $state = [
                'version' => self::VERSION,
                'source' => 0,
                'offset' => 0,
                'windows' => [],
                'failures' => [],
                'candidates' => [],
                'left' => 0,
                'right' => 1,
            ];
        }
        if ($state['version'] !== self::VERSION) {
            throw new IntroAnalysisScratchMissing('The detector checkpoint version has changed; its generation will restart.');
        }
        if ($continue !== null && !$continue()) {
            throw new \RuntimeException('Intro analysis stopped.');
        }
        while (isset($state['retrySources']) && $state['source'] < count($sources) && !in_array($state['source'], $state['retrySources'], true)) {
            ++$state['source'];
        }
        if ($state['source'] < count($sources)) {
            $sourceIndex = $state['source'];
            $source = $sources[$sourceIndex];
            $offset = $state['offset'];
            if ($source['audioStreamIndex'] !== null && $offset < $source['durationMs']) {
                try {
                    $fingerprint = $this->extractor->extract(
                        $source['path'],
                        $source['audioStreamIndex'],
                        $offset,
                        min(self::WINDOW_MS, $source['durationMs'] - $offset),
                        $source['sourceTimestampOrigin'],
                        $continue,
                    );
                    $state['windows'][] = [
                        'key' => hash('sha256', implode('|', [$source['fileHash'], $source['audioStreamIndex'], $source['sourceTimestampOrigin'], $offset, min(self::WINDOW_MS, $source['durationMs'] - $offset), $fingerprint->version])),
                        'anchors' => self::anchors($fingerprint->words),
                        'source' => $sourceIndex,
                        'offset' => $offset,
                        'words' => $fingerprint->words,
                        'step' => $fingerprint->stepMs,
                        'context' => $fingerprint->contextMs,
                        'version' => $fingerprint->version,
                    ];
                } catch (IntroAudioExtractionException $error) {
                    if ($continue !== null && !$continue()) {
                        throw $error;
                    }
                    $state['failures'][$source['linkId']] = $error->getMessage();
                }
                $state['offset'] += self::WINDOW_STEP_MS;
            }
            if (isset($state['failures'][$source['linkId']]) || $source['audioStreamIndex'] === null || $offset + self::WINDOW_MS >= $source['durationMs']) {
                ++$state['source'];
                $state['offset'] = 0;
            }
            return ['state' => $state, 'complete' => false, 'results' => []];
        }

        $windows = $state['windows'];
        $deadline = hrtime(true) + 1_000_000_000;
        $compared = 0;
        $scanned = 0;
        while ($state['left'] < count($windows) - 1) {
            if ($continue !== null && !$continue()) {
                throw new \RuntimeException('Intro analysis stopped.');
            }
            $left = $windows[$state['left']];
            if (!isset($state['pairCandidates'])) {
                $state['pairCandidates'] = self::candidateWindows($windows, $sources, $state['left'], $state['retrySources'] ?? null);
                $state['pairCursor'] = 0;
                ++$scanned;
            }
            $leftWords = null;
            while ($state['pairCursor'] < count($state['pairCandidates']) && $compared < 32 && hrtime(true) < $deadline) {
                if ($continue !== null && !$continue()) {
                    throw new \RuntimeException('Intro analysis stopped.');
                }
                $right = $windows[$state['pairCandidates'][$state['pairCursor']++]];
                $leftWords ??= self::windowWords($left, $loadWords);
                $rightWords = self::windowWords($right, $loadWords);
                foreach ($this->matcher->match($leftWords, $rightWords, $left['step']) as $match) {
                    $this->record($state, $sources, $left, $right, $match['left'], $match['right'], $match['length'], $match['score']);
                    $this->record($state, $sources, $right, $left, $match['right'], $match['left'], $match['length'], $match['score']);
                }
                ++$compared;
            }
            if ($state['pairCursor'] >= count($state['pairCandidates'])) {
                ++$state['left'];
                unset($state['pairCandidates'], $state['pairCursor']);
            }
            if ($compared >= 32 || $scanned >= 8 || hrtime(true) >= $deadline) {
                break;
            }
        }
        if ($state['left'] < count($windows) - 1) {
            return ['state' => $state, 'complete' => false, 'results' => []];
        }

        $results = [];
        foreach ($sources as $source) {
            $chapter = self::chapter($source, $sources);
            if ($chapter !== null) {
                $results[$source['linkId']] = $chapter;
                unset($state['failures'][$source['linkId']]);
                continue;
            }
            if (isset($state['failures'][$source['linkId']]) || $source['audioStreamIndex'] === null) {
                continue;
            }
            $candidates = isset($state['ambiguous'][$source['linkId']]) ? [] : ($state['candidates'][$source['linkId']] ?? []);
            $results[$source['linkId']] = $this->choose($source, $candidates);
        }
        return ['state' => $state, 'complete' => true, 'results' => $results];
    }

    /** @param list<int> $words */
    private static function anchors(array $words): string
    {
        $counts = [];
        foreach ($words as $word) {
            $anchor = $word & 0xffff;
            $counts[$anchor] = ($counts[$anchor] ?? 0) + 1;
        }
        $anchors = array_keys(array_filter($counts, static fn (int $count): bool => $count <= 8));
        sort($anchors, SORT_NUMERIC);
        $sample = array_slice($anchors, 0, 128);
        $packed = pack('v*', ...$sample);
        return base64_encode($packed);
    }

    /**
     * @param array<string,mixed> $window
     * @param null|callable(array<string,mixed>):list<int> $loadWords
     * @return list<int>
     */
    private static function windowWords(array $window, ?callable $loadWords): array
    {
        if (isset($window['words'])) {
            return $window['words'];
        }
        if ($loadWords === null) {
            throw new IntroAnalysisScratchMissing('The fingerprint checkpoint requires its window store.');
        }
        return $loadWords($window);
    }

    /**
     * @param list<array<string,mixed>> $windows
     * @param list<array<string,mixed>> $sources
     * @param list<int>|null $affectedSources
     * @return list<int>
     */
    private static function candidateWindows(array $windows, array $sources, int $left, ?array $affectedSources): array
    {
        $window = $windows[$left];
        $source = $sources[$window['source']];
        $packed = base64_decode($window['anchors'] ?? self::anchors($window['words']), true);
        $anchors = $packed === false ? [] : (unpack('v*', $packed) ?: []);
        $lookup = array_fill_keys($anchors, true);
        $scores = [];
        foreach ($windows as $right => $other) {
            if ($right <= $left) {
                continue;
            }
            if ($affectedSources !== null && !in_array($window['source'], $affectedSources, true) && !in_array($other['source'], $affectedSources, true)) {
                continue;
            }
            $peer = $sources[$other['source']];
            if ($source['episodeId'] === $peer['episodeId'] || $source['fileId'] === $peer['fileId'] || $source['fileHash'] === $peer['fileHash'] || $window['version'] !== $other['version'] || $window['step'] !== $other['step']) {
                continue;
            }
            $packed = base64_decode($other['anchors'] ?? self::anchors($other['words']), true);
            $peerAnchors = $packed === false ? [] : (unpack('v*', $packed) ?: []);
            $shared = 0;
            foreach ($peerAnchors as $anchor) {
                if (isset($lookup[$anchor])) {
                    ++$shared;
                }
            }
            if ($shared >= 2) {
                $scores[$right] = $shared;
            }
        }
        arsort($scores, SORT_NUMERIC);
        return array_slice(array_keys($scores), 0, 64);
    }

    /**
     * @param array<string,mixed> $state
     * @param list<array<string,mixed>> $sources
     * @param array<string,mixed> $window
     * @param array<string,mixed> $peer
     */
    private function record(
        array &$state,
        array $sources,
        array $window,
        array $peer,
        int $word,
        int $peerWord,
        int $length,
        float $score,
    ): void {
        $source = $sources[$window['source']];
        // A word summarizes a context window. Its centre maps back to the acoustic boundary.
        $start = max(0, (int) round($window['offset'] + $word * $window['step'] + $window['context'] / 2));
        $end = min($source['durationMs'], (int) round($window['offset'] + ($word + $length) * $window['step'] + $window['context'] / 2));
        if (!self::owns($source, $sources, $start, $end)) {
            return;
        }
        $reference = self::chapter($sources[$peer['source']], $sources);
        $peerStart = $peer['offset'] + $peerWord * $peer['step'] + $peer['context'] / 2;
        $peerEnd = $peerStart + $length * $peer['step'];
        $isReference = $reference !== null && $peerStart >= $reference['startMs'] - 2000 && $peerEnd <= $reference['endMs'] + 2000;
        if (isset($state['ambiguous'][$source['linkId']])) {
            return;
        }
        foreach ($state['candidates'][$source['linkId']] ?? [] as $index => $candidate) {
            $overlap = min($end, $candidate['endMs']) - max($start, $candidate['startMs']);
            $shorter = min($end - $start, $candidate['endMs'] - $candidate['startMs']);
            if ($candidate['peer'] === $sources[$peer['source']]['episodeId'] && $overlap >= $shorter * 0.8) {
                $state['candidates'][$source['linkId']][$index] = [
                    ...$candidate, 'startMs' => min($start, $candidate['startMs']), 'endMs' => max($end, $candidate['endMs']),
                    'score' => max($score, $candidate['score']), 'reference' => $candidate['reference'] || $isReference,
                ];
                return;
            }
        }
        if (count($state['candidates'][$source['linkId']] ?? []) >= 256) {
            $state['ambiguous'][$source['linkId']] = true;
            unset($state['candidates'][$source['linkId']]);
            return;
        }
        $state['candidates'][$source['linkId']][] = [
            'startMs' => $start,
            'endMs' => $end,
            'score' => $score,
            'peer' => $sources[$peer['source']]['episodeId'],
            'reference' => $isReference,
        ];
    }

    /**
     * @param array<string,mixed> $source
     * @param list<array<string,mixed>> $sources
     * @return array{source:string,startMs:int,endMs:int}|null
     */
    private static function chapter(array $source, array $sources): ?array
    {
        $valid = [];
        foreach ($source['chapters'] as $chapter) {
            $title = trim($chapter['title']);
            if (!in_array(mb_strtolower($title), ['intro', 'opening'], true)) {
                continue;
            }
            $start = (int) round($chapter['start'] * 1000);
            $end = (int) round($chapter['end'] * 1000);
            if (
                is_finite($chapter['start'])
                && is_finite($chapter['end'])
                && $start >= 0
                && $start < $end
                && $end <= $source['durationMs']
                && self::owns($source, $sources, $start, $end)
            ) {
                $valid[] = ['source' => 'chapter', 'startMs' => $start, 'endMs' => $end];
            }
        }
        return count($valid) === 1 ? $valid[0] : null;
    }

    /**
     * @param array<string,mixed> $source
     * @param list<array<string,mixed>> $sources
     */
    private static function owns(array $source, array $sources, int $start, int $end): bool
    {
        $episodes = [];
        foreach ($sources as $other) {
            if ($other['fileId'] === $source['fileId']) {
                $episodes[$other['episodeId']] = true;
            }
        }
        if (count($episodes) === 1 && !($source['ownershipRequired'] ?? false)) {
            return true;
        }
        $owners = [];
        foreach ($source['ownershipRanges'] ?? [] as $range) {
            if ($range['startMs'] <= $start && $end <= $range['endMs']) {
                $owners[$range['episodeId']] = true;
            }
        }
        return count($owners) === 1 && isset($owners[$source['episodeId']]);
    }

    /**
     * @param array<string,mixed> $source
     * @param list<array<string,mixed>> $candidates
     * @return array{source:string,startMs:int,endMs:int}|null
     */
    private function choose(array $source, array $candidates): ?array
    {
        $groups = [];
        foreach ($candidates as $candidate) {
            $merged = false;
            foreach ($groups as &$group) {
                $overlap = min($candidate['endMs'], $group['endMs']) - max($candidate['startMs'], $group['startMs']);
                $shorter = min($candidate['endMs'] - $candidate['startMs'], $group['endMs'] - $group['startMs']);
                if ($overlap >= $shorter * 0.8) {
                    $group['peers'][$candidate['peer']] = true;
                    $group['score'] = max($group['score'], $candidate['score']);
                    $group['startMs'] = min($group['startMs'], $candidate['startMs']);
                    $group['endMs'] = max($group['endMs'], $candidate['endMs']);
                    $group['reference'] = $group['reference'] || $candidate['reference'];
                    $merged = true;
                    break;
                }
            }
            unset($group);
            if (!$merged) {
                $groups[] = [...$candidate, 'peers' => [$candidate['peer'] => true]];
            }
        }
        $rangeStart = 0;
        $rangeEnd = $source['durationMs'];
        foreach ($source['ownershipRanges'] ?? [] as $range) {
            if ($range['episodeId'] === $source['episodeId']) {
                $rangeStart = $range['startMs'];
                $rangeEnd = $range['endMs'];
            }
        }
        $midpoint = $rangeStart + ($rangeEnd - $rangeStart) * 0.5;
        $creditsBoundary = $rangeStart + ($rangeEnd - $rangeStart) * 0.85;
        $groups = array_values(array_filter(
            $groups,
            static fn (array $group): bool => ($group['reference'] || $group['endMs'] < $creditsBoundary)
                && $group['score'] >= 0.8,
        ));
        if (array_any($groups, static fn (array $group): bool => $group['reference'])) {
            $groups = array_values(array_filter($groups, static fn (array $group): bool => $group['reference']));
        }
        if (count($groups) > 1) {
            $early = array_values(array_filter(
                $groups,
                static fn (array $group): bool => $group['startMs'] < $midpoint,
            ));
            if (count($early) === 1) {
                $groups = $early;
            }
        }
        usort($groups, static fn (array $a, array $b): int => count($b['peers']) <=> count($a['peers']));
        if ($groups === [] || (isset($groups[1]) && count($groups[0]['peers']) === count($groups[1]['peers']))) {
            return null;
        }
        return ['source' => 'fingerprint', 'startMs' => $groups[0]['startMs'], 'endMs' => $groups[0]['endMs']];
    }
}
