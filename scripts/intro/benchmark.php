<?php

declare(strict_types=1);

use App\Catalog\Application\Intro\IntroDetector;
use App\Catalog\Application\Intro\EpisodeChapterOwnership;
use App\Catalog\Infrastructure\Intro\TranscodeIntroAudioExtractor;
use App\Transcode\Infrastructure\FFmpeg\RawAudioFingerprintAdapter;
use Symfony\Component\Process\Process;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

$manifestPath = $argv[1] ?? throw new InvalidArgumentException('Usage: php scripts/intro/benchmark.php manifest.json [ffmpeg-path] [development|held-out]');
$ffmpeg = $argv[2] ?? '/usr/bin/ffmpeg';
$splitFilter = $argv[3] ?? null;
if ($splitFilter !== null && !in_array($splitFilter, ['development', 'held-out'], true)) {
    throw new InvalidArgumentException('Unknown split.');
}
$manifest = json_decode(file_get_contents($manifestPath), true, flags: JSON_THROW_ON_ERROR);
$seasons = [];
$identities = [];
$episodeIdentities = [];
$seasonSplits = [];
foreach ($manifest['episodes'] as $row) {
    if (!str_starts_with($row['source']['path'], '/')) {
        $row['source']['path'] = dirname(realpath($manifestPath)) . '/' . $row['source']['path'];
    }
    $key = $row['source']['linkId'];
    if (isset($identities[$key]) || isset($episodeIdentities[$row['episode']]) || !in_array($row['split'], ['development', 'held-out'], true) || !in_array($row['path'], ['chapter', 'fingerprint'], true)) {
        throw new InvalidArgumentException('Manifest identity, split or path is invalid.');
    }
    $identities[$key] = true;
    $episodeIdentities[$row['episode']] = true;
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
$detector = new IntroDetector(new TranscodeIntroAudioExtractor(new RawAudioFingerprintAdapter($ffmpeg)));
$details = [];
foreach ($seasons as $season => $rows) {
    $state = [];
    $failure = null;
    $results = [];
    $sources = array_column($rows, 'source');
    try {
        $ownership = new EpisodeChapterOwnership();
        foreach ($sources as &$source) {
            $probe = new Process([dirname($ffmpeg) . '/ffprobe', '-v', 'error', '-show_chapters', '-of', 'json', $source['path']]);
            $probe->mustRun();
            $chapters = json_decode($probe->getOutput(), true, flags: JSON_THROW_ON_ERROR)['chapters'] ?? [];
            $source['chapters'] = array_map(static fn(array $chapter): array => [
                'start' => (float) $chapter['start_time'], 'end' => (float) $chapter['end_time'],
                'title' => $chapter['tags']['title'] ?? '',
            ], $chapters);
            $peers = array_values(array_filter($rows, static fn(array $row): bool => $row['source']['fileId'] === $source['fileId']));
            $identities = array_map(static fn(array $row): array => [
                'episodeId' => $row['episode'], 'seasonNumber' => $row['seasonNumber'], 'episodeNumber' => $row['episodeNumber'],
            ], $peers);
            $source['ownershipRanges'] = $ownership->resolve($source['chapters'], $identities, $source['durationMs']);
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
        if (!($progress['complete'] ?? false)) {
            throw new RuntimeException('Detector exceeded the benchmark turn bound.');
        }
    } catch (Throwable $error) {
        $failure = $error->getMessage();
    }
    $preparedSources = array_column($sources, null, 'linkId');
    foreach ($rows as $row) {
        $detected = $results[$row['source']['linkId']] ?? null;
        $expected = $row['expected'];
        $errors = $expected !== null && $detected !== null ? [
            'startMs' => $detected['startMs'] - $expected['startMs'],
            'endMs' => $detected['endMs'] - $expected['endMs'],
        ] : null;
        $hit = $expected !== null && $errors !== null && abs($errors['startMs']) <= 2000 && abs($errors['endMs']) <= 2000;
        $details[] = [
            'season' => $season, 'split' => $row['split'], 'episode' => $row['episode'],
            'edition' => $row['edition'], 'fileHash' => $row['source']['fileHash'],
            'ownershipRanges' => $preparedSources[$row['source']['linkId']]['ownershipRanges'] ?? [],
            'path' => $row['path'], 'expected' => $expected, 'detected' => $detected,
            'boundaryErrorMs' => $errors, 'hit' => $hit,
            'falseSegment' => $expected === null && $detected !== null,
            'failure' => $failure ?? ($state['failures'][$row['source']['linkId']] ?? null),
        ];
    }
}
$counts = [];
foreach (['all', 'development', 'held-out'] as $split) {
    foreach (['all', 'chapter', 'fingerprint'] as $path) {
        $group = array_filter($details, static fn(array $row): bool => ($split === 'all' || $row['split'] === $split) && ($path === 'all' || $row['path'] === $path));
        $positive = count(array_filter($group, static fn(array $row): bool => $row['expected'] !== null));
        $negative = count($group) - $positive;
        $hits = count(array_filter($group, static fn(array $row): bool => $row['hit']));
        $falseSegments = count(array_filter($group, static fn(array $row): bool => $row['falseSegment']));
        $counts[$split][$path] = [
            'introHits' => $hits, 'introEpisodes' => $positive, 'introHitRate' => $positive ? $hits / $positive : null,
            'falseSegments' => $falseSegments, 'noIntroEpisodes' => $negative, 'falseSegmentRate' => $negative ? $falseSegments / $negative : null,
            'failedEpisodes' => count(array_filter($group, static fn(array $row): bool => $row['failure'] !== null)),
        ];
    }
}
$version = new Process([$ffmpeg, '-version']);
$version->mustRun();
$hashes = [];
foreach ([
    'src/Catalog/Application/Intro/IntroDetector.php',
    'src/Catalog/Application/Intro/EpisodeChapterOwnership.php',
    'src/Catalog/Application/Intro/AudioFingerprint.php',
    'src/Catalog/Application/Intro/FingerprintMatcher.php',
    'src/Catalog/Infrastructure/Intro/TranscodeIntroAudioExtractor.php',
    'src/Transcode/Infrastructure/FFmpeg/RawAudioFingerprintAdapter.php',
] as $path) {
    $hashes[$path] = hash_file('sha256', dirname(__DIR__, 2) . '/' . $path);
}
echo json_encode([
    'testSetVersion' => $manifest['version'], 'kind' => $manifest['kind'],
    'manifestSha256' => hash_file('sha256', $manifestPath), 'toleranceMs' => 2000,
    'detectorVersion' => IntroDetector::VERSION,
    'fingerprintVersion' => RawAudioFingerprintAdapter::VERSION,
    'detectorSourceSha256' => $hashes, 'ffmpegVersion' => strtok($version->getOutput(), "\n"),
    'counts' => $counts, 'episodes' => $details,
], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
exit(count(array_filter($details, static fn(array $row): bool => $row['failure'] !== null)) > 0 ? 1 : 0);
