<?php

declare(strict_types=1);

use App\Catalog\Application\Intro\EpisodeChapterOwnership;
use App\Catalog\Application\Intro\FingerprintMatcher;
use App\Catalog\Application\Outro\OutroDetector;
use App\Catalog\Infrastructure\Intro\TranscodeIntroAudioExtractor;
use App\Catalog\Infrastructure\Outro\TranscodeOutroVisualEvidence;
use App\Transcode\Infrastructure\FFmpeg\RawCreditFramesAdapter;
use App\Transcode\Infrastructure\FFmpeg\RawAudioFingerprintAdapter;
use Symfony\Component\Process\Process;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

/** @return array<string,string> */
function benchmarkSourceHashes(): array
{
    $hashes = [];
    foreach ([
        'src/Catalog/Application/Outro/OutroDetector.php',
        'src/Catalog/Application/Outro/CreditCardOnset.php',
        'src/Catalog/Application/Outro/EpisodeTimelineRead.php',
        'src/Catalog/Application/Intro/EpisodeChapterOwnership.php',
        'src/Catalog/Application/Intro/FingerprintMatcher.php',
        'src/Catalog/Infrastructure/Outro/TranscodeOutroVisualEvidence.php',
        'src/Transcode/Infrastructure/FFmpeg/RawAudioFingerprintAdapter.php',
        'src/Transcode/Infrastructure/FFmpeg/RawCreditFramesAdapter.php',
    ] as $path) {
        $hashes[$path] = hash_file('sha256', dirname(__DIR__, 2) . '/' . $path);
    }

    return $hashes;
}

$sourceHashes = benchmarkSourceHashes();
$manifestPath = $argv[1] ?? throw new InvalidArgumentException('Usage: php scripts/outro/benchmark.php manifest.json [ffmpeg-path] [development|held-out]');
$ffmpeg = $argv[2] ?? '/usr/bin/ffmpeg';
$splitFilter = $argv[3] ?? null;
if ($splitFilter !== null && !in_array($splitFilter, ['development', 'held-out'], true)) {
    throw new InvalidArgumentException('Unknown split.');
}
$manifest = json_decode(file_get_contents($manifestPath), true, flags: JSON_THROW_ON_ERROR);
$seasons = $identities = $episodeIdentities = $seasonSplits = [];
foreach ($manifest['episodes'] as $row) {
    if (!str_starts_with($row['source']['path'], '/')) {
        $row['source']['path'] = dirname(realpath($manifestPath)) . '/' . $row['source']['path'];
    }
    $key = $row['source']['linkId'];
    if (isset($identities[$key]) || isset($episodeIdentities[$row['episode']]) || !in_array($row['split'], ['development', 'held-out'], true) || !in_array($row['path'], ['chapter', 'fingerprint'], true)) {
        throw new InvalidArgumentException('Manifest identity, split or path is invalid.');
    }
    $identities[$key] = $episodeIdentities[$row['episode']] = true;
    if (isset($seasonSplits[$row['season']]) && $seasonSplits[$row['season']] !== $row['split']) {
        throw new InvalidArgumentException('Development and held-out sets must use distinct seasons.');
    }
    $seasonSplits[$row['season']] = $row['split'];
    if ($splitFilter !== null && $row['split'] !== $splitFilter) {
        continue;
    }
    if (hash_file('sha256', $row['source']['path']) !== $row['source']['fileHash']) {
        throw new InvalidArgumentException('Manifest file hash does not match the selected edition.');
    }
    $seasons[$row['season']][] = $row;
}
$detector = new OutroDetector(
    new TranscodeIntroAudioExtractor(new RawAudioFingerprintAdapter($ffmpeg)),
    new FingerprintMatcher(),
    new TranscodeOutroVisualEvidence(new RawCreditFramesAdapter($ffmpeg)),
);
$details = [];
foreach ($seasons as $season => $rows) {
    $state = $results = [];
    $failure = null;
    $sources = array_column($rows, 'source');
    try {
        foreach ($sources as &$source) {
            $probe = new Process([dirname($ffmpeg) . '/ffprobe', '-v', 'error', '-show_chapters', '-of', 'json', $source['path']]);
            $probe->mustRun();
            $chapters = json_decode($probe->getOutput(), true, flags: JSON_THROW_ON_ERROR)['chapters'] ?? [];
            $source['chapters'] = array_map(static fn(array $chapter): array => [
                'start' => (float) $chapter['start_time'], 'end' => (float) $chapter['end_time'], 'title' => $chapter['tags']['title'] ?? '',
            ], $chapters);
            $peers = array_values(array_filter($rows, static fn(array $row): bool => $row['source']['fileId'] === $source['fileId']));
            $source['ownershipRequired'] = count($peers) > 1;
            $source['ownershipRanges'] = new EpisodeChapterOwnership()->resolve($source['chapters'], array_map(static fn(array $row): array => [
                'episodeId' => $row['episode'], 'seasonNumber' => $row['seasonNumber'], 'episodeNumber' => $row['episodeNumber'],
            ], $peers), $source['durationMs']);
        }
        unset($source);
        for ($turn = 0; $turn < 100000; ++$turn) {
            $progress = $detector->advance($sources, $state);
            $state = $progress['state'];
            if ($progress['complete']) {
                $results = $progress['results'];
                break;
            }
        }
        if (!$progress['complete']) {
            throw new RuntimeException('Detector exceeded the benchmark turn bound.');
        }
    } catch (Throwable $error) {
        $failure = $error->getMessage();
    }
    $prepared = array_column($sources, null, 'linkId');
    foreach ($rows as $row) {
        $key = $row['source']['linkId'];
        $detected = $results[$key] ?? null;
        $expected = $row['expectedStartMs'];
        $error = $expected !== null && $detected !== null ? $detected['startMs'] - $expected : null;
        $hit = $error !== null && abs($error) <= 2000;
        $details[] = [
            'season' => $season, 'split' => $row['split'], 'episode' => $row['episode'], 'edition' => $row['edition'],
            'case' => $row['case'] ?? null, 'labelIntervalMs' => isset($row['lastAbsentSampleMs'], $row['firstPresentSampleMs']) ? [$row['lastAbsentSampleMs'], $row['firstPresentSampleMs']] : null, 'fileHash' => $row['source']['fileHash'], 'path' => $row['path'],
            'ownershipRanges' => $prepared[$key]['ownershipRanges'] ?? [], 'expectedStartMs' => $expected,
            'detected' => $detected, 'signedStartErrorMs' => $error, 'hit' => $hit,
            'candidateStartsMs' => array_column($state['candidates'][$key] ?? [], 'startMs') |> array_unique(...) |> array_values(...),
            'candidateOverflow' => isset($state['ambiguous'][$key]),
            'expectedAbstention' => $row['expectedAbstention'] ?? false,
            'servable' => match ($detected['source'] ?? null) {
                'chapter' => true,
                'fingerprint' => OutroDetector::FINGERPRINT_QUALIFIED,
                default => false,
            },
            'failure' => $failure ?? ($state['failures'][$key] ?? null),
        ];
    }
}
$counts = [];
foreach (['all', 'development', 'held-out'] as $split) {
    foreach (['all', 'chapter', 'fingerprint'] as $path) {
        $group = array_values(array_filter($details, static fn(array $row): bool => ($split === 'all' || $row['split'] === $split) && ($path === 'all' || $row['path'] === $path)));
        $count = static fn(callable $predicate): int => count(array_filter($group, $predicate));
        $positive = $count(static fn(array $r): bool => $r['expectedStartMs'] !== null);
        $negative = count($group) - $positive;
        $hits = $count(static fn(array $r): bool => $r['hit']);
        $falseTriggers = $count(static fn(array $r): bool => $r['detected'] !== null && !$r['hit']);
        $counts[$split][$path] = [
            'labeledCredits' => $positive, 'hitsWithinTolerance' => $hits, 'hitRate' => $positive ? $hits / $positive : null,
            'misses' => $count(static fn(array $r): bool => $r['expectedStartMs'] !== null && $r['detected'] === null),
            'prematureStarts' => $count(static fn(array $r): bool => $r['signedStartErrorMs'] !== null && $r['signedStartErrorMs'] < -2000),
            'otherWrongStarts' => $count(static fn(array $r): bool => $r['signedStartErrorMs'] !== null && $r['signedStartErrorMs'] > 2000),
            'falseTriggers' => $falseTriggers, 'noCreditLabels' => $negative,
            'falseTriggersOnNoCreditLabels' => $count(static fn(array $r): bool => $r['expectedStartMs'] === null && $r['detected'] !== null),
            'servedHits' => $count(static fn(array $r): bool => $r['servable'] && $r['hit']),
            'servedFalseTriggers' => $count(static fn(array $r): bool => $r['servable'] && !$r['hit']),
            'failedEpisodes' => $count(static fn(array $r): bool => $r['failure'] !== null),
        ];
    }
}
if ($sourceHashes !== benchmarkSourceHashes()) {
    throw new RuntimeException('Detector source changed during evaluation; discard this run and freeze the source before retrying.');
}
$version = new Process([$ffmpeg, '-version']);
$version->mustRun();
echo json_encode([
    'testSetVersion' => $manifest['version'], 'kind' => $manifest['kind'], 'manifestSha256' => hash_file('sha256', $manifestPath),
    'toleranceMs' => 2000, 'detectorVersion' => OutroDetector::VERSION, 'fingerprintQualified' => OutroDetector::FINGERPRINT_QUALIFIED,
    'detectorSourceSha256' => $sourceHashes, 'ffmpegVersion' => strtok($version->getOutput(), "\n"),
    'counts' => $counts, 'episodes' => $details,
], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
exit(count(array_filter($details, static fn(array $row): bool => $row['failure'] !== null)) > 0 ? 1 : 0);
