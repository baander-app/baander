<?php

declare(strict_types=1);

namespace App\Catalog\Application\Outro;

use App\Catalog\Application\Intro\FingerprintMatcher;
use App\Catalog\Application\Intro\IntroAnalysisScratchMissing;
use App\Catalog\Application\Intro\IntroAudioExtractorInterface;
use App\Catalog\Application\Intro\IntroAudioExtractionException;

final readonly class OutroDetector
{
    public const string VERSION = 'outro-audio-visual-v3';
    public const bool FINGERPRINT_QUALIFIED = false;
    private const int WINDOW_MS = 180_000;
    private const int STEP_MS = 60_000;

    public function __construct(
        private IntroAudioExtractorInterface $extractor,
        private FingerprintMatcher $matcher = new FingerprintMatcher(),
        private ?OutroVisualEvidenceInterface $visual = null,
    ) {
    }

    /**
     * @param list<array<string,mixed>> $sources
     * @param array<string,mixed> $state
     * @param null|callable():bool $continue
     * @param null|callable(array<string,mixed>):list<int> $loadWords
     * @return array{state:array<string,mixed>,complete:bool,results:array<string,array{source:string,startMs:int}|null>}
     */
    public function advance(array $sources, array $state = [], ?callable $continue = null, ?callable $loadWords = null): array
    {
        if ($state === []) {
            $chapters = [];
            foreach ($sources as $source) {
                $chapters[$source['linkId']] = self::chapter($source);
            }
            $state = ['version' => self::VERSION, 'chapters' => $chapters, 'source' => 0, 'offset' => 0,
                'windows' => [], 'left' => 0, 'right' => 0, 'candidates' => [], 'failures' => []];
            if (!in_array(null, $chapters, true) || count($sources) < 2) {
                return ['state' => $state, 'complete' => true, 'results' => $chapters];
            }
        }
        if ($state['version'] !== self::VERSION) {
            throw new IntroAnalysisScratchMissing('The outro detector checkpoint version changed.');
        }
        self::check($continue);
        if (isset($state['visualTasks'])) {
            return $this->inspectVisualTask($sources, $state, $continue);
        }
        while ($state['source'] < count($sources)) {
            $index = $state['source'];
            $source = $sources[$index];
            $range = self::range($source);
            if ($range === null || $source['audioStreamIndex'] === null || isset($state['failedFiles'][$source['fileId']])) {
                ++$state['source'];
                $state['offset'] = 0;
                continue;
            }
            $offset = $range['startMs'] + $state['offset'];
            $duration = min(self::WINDOW_MS, $range['endMs'] - $offset);
            $key = hash('xxh128', json_encode([$source['fileHash'], $source['audioStreamIndex'],
                $source['sourceTimestampOrigin'], $offset, $duration, self::VERSION], JSON_THROW_ON_ERROR));
            $existing = array_find_key($state['windows'], static fn (array $window): bool => $window['key'] === $key);
            if ($existing === null) {
                try {
                    $fingerprint = $this->extractor->extract(
                        $source['path'],
                        $source['audioStreamIndex'],
                        $offset,
                        $duration,
                        $source['sourceTimestampOrigin'],
                        $continue
                    );
                } catch (IntroAudioExtractionException $error) {
                    if (!$error->sourceFailure || ($continue !== null && !$continue())) {
                        throw $error;
                    }
                    self::failFile($sources, $state, $source['fileId'], $error->getMessage());
                    ++$state['source'];
                    $state['offset'] = 0;

                    return ['state' => $state, 'complete' => false, 'results' => []];
                }
                $state['windows'][] = ['key' => $key, 'sources' => [$index], 'source' => $index, 'offset' => $offset,
                    'words' => $fingerprint->words, 'anchors' => self::anchors($fingerprint->words), 'step' => $fingerprint->stepMs,
                    'context' => $fingerprint->contextMs, 'version' => $fingerprint->version];
            } else {
                $state['windows'][$existing]['sources'][] = $index;
            }
            $state['offset'] += self::STEP_MS;
            if ($offset + self::WINDOW_MS >= $range['endMs']) {
                ++$state['source'];
                $state['offset'] = 0;
            }
            return ['state' => $state, 'complete' => false, 'results' => []];
        }

        $deadline = hrtime(true) + 1_000_000_000;
        $compared = 0;
        $count = count($state['windows']);
        while ($state['left'] < $count && $compared < 32 && hrtime(true) < $deadline) {
            self::check($continue);
            $left = $state['windows'][$state['left']];
            if ($state['right'] >= $count) {
                ++$state['left'];
                $state['right'] = 0;
                continue;
            }
            $right = $state['windows'][$state['right']++];
            if (count(array_intersect($left['anchors'], $right['anchors'])) < 2) {
                continue;
            }
            foreach ($left['sources'] as $targetIndex) {
                $target = $sources[$targetIndex];
                if ($state['chapters'][$target['linkId']] !== null) {
                    continue;
                }
                foreach ($right['sources'] as $referenceIndex) {
                    $reference = $sources[$referenceIndex];
                    $point = $state['chapters'][$reference['linkId']]['startMs'] ?? null;
                    if ($target['episodeId'] === $reference['episodeId']
                        || $target['fileId'] === $reference['fileId'] || $target['fileHash'] === $reference['fileHash']
                        || $left['version'] !== $right['version'] || $left['step'] !== $right['step']
                        || ($point !== null && ($point < $right['offset'] || $point >= $right['offset'] + self::WINDOW_MS))) {
                        continue;
                    }
                    ++$compared;
                    $matches = $this->matcher->match(self::words($left, $loadWords), self::words($right, $loadWords), $left['step']);
                    foreach ($matches as $match) {
                        $referenceStart = $right['offset'] + $match['right'] * $right['step'] + $right['context'] / 2;
                        $referenceEnd = $referenceStart + $match['length'] * $right['step'];
                        if (($point !== null && ($point < $referenceStart - 2000 || $point > $referenceEnd)) || $match['score'] < 0.8) {
                            continue;
                        }
                        $start = (int) round($left['offset'] + $match['left'] * $left['step'] + $left['context'] / 2 + ($point ?? $referenceStart) - $referenceStart);
                        $range = self::range($target);
                        if ($range === null || $start < $range['startMs'] || $start >= $range['endMs']) {
                            continue;
                        }
                        self::recordCandidate($state, $target['linkId'], [
                            'startMs' => $start, 'peer' => $reference['episodeId'],
                            'reference' => $point !== null, 'referenceSource' => $point !== null ? $referenceIndex : null,
                        ]);
                    }
                }
            }
        }
        if ($state['left'] < $count) {
            return ['state' => $state, 'complete' => false, 'results' => []];
        }
        $state['visualResults'] = $state['chapters'];
        $state['visualTasks'] = [];
        foreach ($sources as $index => $source) {
            $key = $source['linkId'];
            if ($state['chapters'][$key] === null && !isset($state['ambiguous'][$key]) && $this->visual !== null) {
                foreach (self::groups($state['candidates'][$key] ?? []) as $group) {
                    $state['visualTasks'][] = ['source' => $index, ...$group];
                }
            }
        }
        $state['visualCursor'] = 0;

        return $this->inspectVisualTask($sources, $state, $continue);
    }

    /**
     * @param list<array<string,mixed>> $sources
     * @param array<string,mixed> $state
     * @param null|callable():bool $continue
     * @return array{state:array<string,mixed>,complete:bool,results:array<string,array{source:string,startMs:int}|null>}
     */
    private function inspectVisualTask(array $sources, array $state, ?callable $continue): array
    {
        $task = $state['visualTasks'][$state['visualCursor']] ?? null;
        if ($task === null) {
            return ['state' => $state, 'complete' => true, 'results' => $state['visualResults']];
        }
        ++$state['visualCursor'];
        $source = $sources[$task['source']];
        if (isset($state['failedFiles'][$source['fileId']])) {
            return ['state' => $state, 'complete' => false, 'results' => []];
        }
        $range = self::range($source);
        if ($range !== null && $this->visual !== null) {
            $start = max($range['startMs'], $task['startMs'] - 20_000);
            $end = min($range['endMs'], $start + 60_000);
            try {
                $frames = $this->visual->frames($source['path'], $start, $end - $start, $source['sourceTimestampOrigin'], $continue);
            } catch (OutroVisualExtractionException $error) {
                if (!$error->sourceFailure || ($continue !== null && !$continue())) {
                    throw $error;
                }
                self::failFile($sources, $state, $source['fileId'], $error->getMessage());

                return ['state' => $state, 'complete' => false, 'results' => []];
            }
            $referenceFrame = null;
            if ($task['referenceSource'] !== null) {
                $reference = $sources[$task['referenceSource']];
                $referencePoint = ($state['chapters'][$reference['linkId']]['startMs'] ?? PHP_INT_MAX);
                $referenceRange = self::range($reference);
                if (!isset($state['failedFiles'][$reference['fileId']]) && $referenceRange !== null && $referencePoint < $referenceRange['endMs'] - 1000) {
                    $referencePoint += 1000;
                    try {
                        $referenceFrames = $this->visual->frames($reference['path'], $referencePoint, min(1000, $referenceRange['endMs'] - $referencePoint), $reference['sourceTimestampOrigin'], $continue);
                        $referenceFrame = $referenceFrames[0] ?? null;
                    } catch (OutroVisualExtractionException $error) {
                        if (!$error->sourceFailure || ($continue !== null && !$continue())) {
                            throw $error;
                        }
                        self::failFile($sources, $state, $reference['fileId'], $error->getMessage());
                    }
                }
            }
            $point = new CreditCardOnset()->find($frames, $task['reference'], $referenceFrame);
            if ($point !== null) {
                $link = $source['linkId'];
                $state['visualOnsets'][$link][] = $point;
                $first = min($state['visualOnsets'][$link]);
                $last = max($state['visualOnsets'][$link]);
                // Recurring music under separate credit cards cannot distinguish opening from closing credits.
                $state['visualResults'][$link] = $last - $first > 2000
                    ? null
                    : ['source' => 'fingerprint', 'startMs' => $first];
            }
        }

        return ['state' => $state, 'complete' => false, 'results' => []];
    }

    /**
     * @param list<array<string,mixed>> $sources
     * @param array<string,mixed> $state
     */
    private static function failFile(array $sources, array &$state, string $fileId, string $message): void
    {
        $state['failedFiles'][$fileId] = true;
        $indices = [];
        foreach ($sources as $index => $source) {
            if ($source['fileId'] !== $fileId) {
                continue;
            }
            $indices[] = $index;
            $link = $source['linkId'];
            $state['failures'][$link] = $message;
            $state['chapters'][$link] = null;
            if (isset($state['visualResults'])) {
                $state['visualResults'][$link] = null;
            }
            unset($state['candidates'][$link]);
        }
        $state['windows'] = array_values(array_filter($state['windows'], static fn (array $window): bool => array_intersect($window['sources'], $indices) === []));
    }

    /** @param array<string,mixed> $source
     * @return array{startMs:int,endMs:int}|null
     */
    public static function range(array $source): ?array
    {
        if (!($source['ownershipRequired'] ?? false)) {
            return ['startMs' => 0, 'endMs' => $source['durationMs']];
        }
        $ranges = array_values(array_filter(
            $source['ownershipRanges'] ?? [],
            static fn (array $range): bool => $range['episodeId'] === $source['episodeId']
        ));

        return count($ranges) === 1 ? ['startMs' => $ranges[0]['startMs'], 'endMs' => $ranges[0]['endMs']] : null;
    }

    /** @param array<string,mixed> $source
     * @return array{source:string,startMs:int}|null
     */
    private static function chapter(array $source): ?array
    {
        $range = self::range($source);
        if ($range === null) {
            return null;
        }
        $points = [];
        foreach ($source['chapters'] as $chapter) {
            if (!in_array($chapter['title'] |> trim(...) |> mb_strtolower(...), ['end credits', 'closing credits', 'ending credits'], true)
                || !is_finite($chapter['start']) || !is_finite($chapter['end'])) {
                continue;
            }
            $start = (int) round($chapter['start'] * 1000);
            $end = (int) round($chapter['end'] * 1000);
            if ($range['startMs'] <= $start && $start < $end && $end <= $range['endMs']) {
                $points[] = $start;
            }
        }

        return $points === [] ? null : ['source' => 'chapter', 'startMs' => min($points)];
    }

    /** @param array<string,mixed> $state
     * @param array{startMs:int,peer:string,reference:bool,referenceSource:?int} $candidate
     */
    private static function recordCandidate(array &$state, string $link, array $candidate): void
    {
        foreach ($state['candidates'][$link] ?? [] as $index => $known) {
            if ($known['peer'] === $candidate['peer'] && abs($known['startMs'] - $candidate['startMs']) <= 2000) {
                if ($candidate['reference']) {
                    $state['candidates'][$link][$index] = $candidate;
                }
                return;
            }
        }
        if (count($state['candidates'][$link] ?? []) < 256) {
            $state['candidates'][$link][] = $candidate;
        } else {
            $state['ambiguous'][$link] = true;
        }
    }

    /**
     * @param list<array{startMs:int,peer:string,reference:bool,referenceSource:?int}> $candidates
     * @return list<array{startMs:int,reference:bool,referenceSource:?int}>
     */
    private static function groups(array $candidates): array
    {
        usort($candidates, static fn (array $a, array $b): int => $a['startMs'] <=> $b['startMs']);
        $groups = [];
        foreach ($candidates as $candidate) {
            $key = array_key_last($groups);
            if ($key === null || $candidate['startMs'] - $groups[$key]['startMs'] > 2000) {
                $groups[] = ['startMs' => $candidate['startMs'], 'peers' => [$candidate['peer'] => true], 'reference' => $candidate['reference'], 'referenceSource' => $candidate['referenceSource']];
            } else {
                $groups[$key]['peers'][$candidate['peer']] = true;
                $groups[$key]['reference'] = $groups[$key]['reference'] || $candidate['reference'];
                $groups[$key]['referenceSource'] ??= $candidate['referenceSource'];
            }
        }
        $qualified = [];
        foreach ($groups as $group) {
            if (count($group['peers']) >= 2) {
                $qualified[] = ['startMs' => $group['startMs'], 'reference' => $group['reference'], 'referenceSource' => $group['referenceSource']];
            }
        }

        return array_slice($qualified, 0, 4);
    }

    /** @param list<int> $words
     * @return list<int>
     */
    private static function anchors(array $words): array
    {
        $counts = [];
        foreach ($words as $word) {
            $anchor = $word & 0xffff;
            $counts[$anchor] = ($counts[$anchor] ?? 0) + 1;
        }
        $anchors = array_keys(array_filter($counts, static fn (int $count): bool => $count <= 8));
        sort($anchors, SORT_NUMERIC);

        return array_slice($anchors, 0, 128);
    }

    /** @param array<string,mixed> $window
     * @param null|callable(array<string,mixed>):list<int> $loadWords
     * @return list<int>
     */
    private static function words(array $window, ?callable $loadWords): array
    {
        if (isset($window['words'])) {
            return $window['words'];
        }
        if ($loadWords === null) {
            throw new IntroAnalysisScratchMissing('The outro checkpoint requires its window store.');
        }

        return $loadWords($window);
    }

    /** @param null|callable():bool $continue */
    private static function check(?callable $continue): void
    {
        if ($continue !== null && !$continue()) {
            throw new \RuntimeException('Outro analysis stopped.');
        }
    }
}
