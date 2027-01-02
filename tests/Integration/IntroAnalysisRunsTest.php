<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Catalog\Application\Port\IntroDecisionStoreInterface;
use App\Catalog\Infrastructure\Doctrine\DbalIntroAnalysisRuns;
use App\Shared\Domain\Model\Uuid;
use App\Tests\Fixtures\Catalog\ArtistImportIdentityRace;
use App\Tests\Support\FixtureTables;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use App\Catalog\Application\Intro\IntroAnalysisCapacityExceeded;
use Doctrine\DBAL\ParameterType;
use PHPUnit\Framework\Attributes\DataProvider;
use App\Catalog\Application\Intro\IntroAnalysisScratchMissing;
use App\Catalog\Application\Intro\AudioFingerprint;
use App\Catalog\Application\Intro\IntroAudioExtractorInterface;
use App\Catalog\Application\Intro\IntroDetector;
use App\Catalog\Infrastructure\Doctrine\Repository\IntroDecisionStore;
use App\Library\Infrastructure\Doctrine\Repository\LibraryFileIndexRepository;
use App\Library\Infrastructure\LibraryFileAvailability;
use App\Shared\Domain\Model\PublicId;
use Symfony\Component\Process\Process;

final class IntroAnalysisRunsTest extends TestCase
{
    private Connection $connection;
    private Connection $observer;
    private string $schema;
    private Uuid $library;
    private Uuid $season;
    private string $series;
    private DbalIntroAnalysisRuns $runs;

    protected function setUp(): void
    {
        if (!getenv('OUTBOX_TEST_DATABASE_URL')) {
            self::markTestSkipped('Set OUTBOX_TEST_DATABASE_URL to disposable PostgreSQL.');
        }
        $this->connection = ArtistImportIdentityRace::connect('public');
        $this->schema = 'intro_runs_' . bin2hex(random_bytes(6));
        $this->connection->executeStatement('CREATE SCHEMA ' . $this->schema);
        $this->connection->executeStatement('SET search_path TO ' . $this->schema . ', public');
        $tables = [
            'libraries', 'tv_series', 'tv_seasons', 'tv_episodes', 'videos', 'video_placements', 'video_placement_episode',
            'library_file_index', 'catalog_intro_runs', 'catalog_intro_windows', 'catalog_intro_decisions',
        ];
        FixtureTables::copy($this->connection, $tables);
        FixtureTables::copyTriggers($this->connection, $tables, 'intro_analysis_%');
        $this->library = Uuid::v7();
        $this->series = Uuid::v7()->toString();
        $this->connection->insert('libraries', [
            'id' => $this->library->toString(), 'public_id' => new PublicId()->toString(), 'name' => 'TV', 'slug' => 'tv',
            'path' => '/media/tv', 'type' => 'tv_show', 'intro_analysis_enabled' => 'true', 'created_at' => 'now', 'updated_at' => 'now',
        ]);
        $this->connection->insert('tv_series', [
            'id' => $this->series, 'public_id' => new PublicId()->toString(), 'library_id' => $this->library->toString(),
            'folder_path' => 'Show', 'name' => 'Show', 'created_at' => 'now', 'updated_at' => 'now',
        ]);
        $this->season = Uuid::fromString($this->insertSeason(1));
        $this->observer = ArtistImportIdentityRace::connect($this->schema);
        $this->runs = new DbalIntroAnalysisRuns($this->connection, $this->createStub(IntroDecisionStoreInterface::class));
    }

    protected function tearDown(): void
    {
        if (isset($this->connection)) {
            if (isset($this->observer)) {
                $this->observer->close();
            }
            $this->connection->executeStatement('DROP SCHEMA ' . $this->schema . ' CASCADE');
            $this->connection->close();
        }
    }

    public function testDuplicateDeliveryCoalescesAndCheckpointResumes(): void
    {
        $claim = $this->runs->claim();
        self::assertNotNull($claim);
        $other = new DbalIntroAnalysisRuns($this->observer, $this->createStub(IntroDecisionStoreInterface::class));
        self::assertNull($other->claim());
        self::assertTrue($this->runs->finish($claim, ['source' => 2], false, []));
        $resumed = $other->claim();
        self::assertNotNull($resumed);
        self::assertSame(['source' => 2], $resumed['state']);
        self::assertNotSame($claim['token'], $resumed['token']);
        self::assertFalse($this->runs->finish($claim, [], true, []));
    }

    public function testRerunFencesPreviousWorkerAndKeepsPendingWork(): void
    {
        $claim = $this->runs->claim();
        self::assertNotNull($claim);
        $other = new DbalIntroAnalysisRuns($this->observer, $this->createStub(IntroDecisionStoreInterface::class));
        $other->requestSeason($this->library, $this->season);
        self::assertFalse($this->runs->current($claim));
        self::assertFalse($this->runs->finish($claim, [], true, []));
        $this->runs->release($claim);
        $this->connection->executeStatement("UPDATE catalog_intro_runs SET due_at = clock_timestamp() - interval '1 second'");
        $next = $other->claim();
        self::assertNotNull($next);
        self::assertGreaterThan($claim['generation'], $next['generation']);
        self::assertSame([], $next['state']);
    }

    public function testDisableThenImmediateEnableFencesAClaim(): void
    {
        $claim = $this->runs->claim();
        self::assertNotNull($claim);
        $this->observer->executeStatement('UPDATE libraries SET intro_analysis_enabled = false');
        self::assertSame($claim['generation'] + 1, (int) $this->connection->fetchOne('SELECT requested_generation FROM catalog_intro_runs'));
        $this->observer->executeStatement('UPDATE libraries SET intro_analysis_enabled = true');
        self::assertSame($claim['generation'] + 2, (int) $this->connection->fetchOne('SELECT requested_generation FROM catalog_intro_runs'));
        self::assertFalse($this->runs->current($claim));
        self::assertFalse($this->runs->finish($claim, [], true, []));
    }

    public function testExpiredLeaseCanBeRecoveredWithoutOldPublication(): void
    {
        $claim = $this->runs->claim();
        self::assertNotNull($claim);
        $this->connection->executeStatement("UPDATE catalog_intro_runs SET lease_until = clock_timestamp() - interval '1 second'");
        $next = $this->runs->claim();
        self::assertNotNull($next);
        self::assertFalse($this->runs->current($claim));
        self::assertTrue($this->runs->finish($next, [], true, []));
        self::assertFalse($this->runs->pending());
    }

    public function testFileAvailabilityChangesDirtyOnlyTheAffectedSeason(): void
    {
        $episode = $this->insertEpisode($this->season->toString());
        $placement = $this->insertPlacement($this->insertVideo('first-hash'), 'episode.mkv');
        $this->insertLink($placement, $episode);
        $index = $this->insertIndexedFile('/media/tv/episode.mkv', 'first-hash');
        $claim = $this->runs->claim();
        self::assertNotNull($claim);
        $this->observer->executeStatement('UPDATE video_placements SET relative_path = relative_path WHERE id = ?', [$placement]);
        self::assertTrue($this->runs->current($claim));
        $this->observer->executeStatement('UPDATE library_file_index SET available = true WHERE id = ?', [$index]);
        self::assertTrue($this->runs->current($claim));
        $this->observer->executeStatement('UPDATE library_file_index SET available = false WHERE id = ?', [$index]);
        self::assertFalse($this->runs->current($claim));
    }

    public function testEpisodeMoveDirtiesBothSeasons(): void
    {
        $otherSeason = $this->insertSeason(2);
        $episode = $this->insertEpisode($this->season->toString());
        $before = $this->connection->fetchAllKeyValue('SELECT season_id, requested_generation FROM catalog_intro_runs');
        $this->observer->executeStatement('UPDATE tv_episodes SET season_id = ? WHERE id = ?', [$otherSeason, $episode]);
        $after = $this->connection->fetchAllKeyValue('SELECT season_id, requested_generation FROM catalog_intro_runs');
        self::assertSame((int) $before[$this->season->toString()] + 1, (int) $after[$this->season->toString()]);
        self::assertSame((int) $before[$otherSeason] + 1, (int) $after[$otherSeason]);
    }

    public function testProbeRefreshDirtiesItsSeasonButUnrelatedVideoDoesNot(): void
    {
        $episode = $this->insertEpisode($this->season->toString());
        $video = $this->insertVideo('source-hash');
        $this->insertLink($this->insertPlacement($video, 'episode.mkv'), $episode);
        $unrelated = $this->insertVideo('other-hash');
        $claim = $this->runs->claim();
        self::assertNotNull($claim);
        $this->observer->executeStatement("UPDATE videos SET probe = '{\"duration\":300}' WHERE id = ?", [$unrelated]);
        self::assertTrue($this->runs->current($claim));
        $this->observer->executeStatement("UPDATE videos SET probe = '{\"duration\":300}' WHERE id = ?", [$video]);
        self::assertFalse($this->runs->current($claim));
    }

    public function testLibraryRelocationFencesTheOldSourcePaths(): void
    {
        $claim = $this->runs->claim();
        self::assertNotNull($claim);
        $this->observer->executeStatement("UPDATE libraries SET path = '/media/moved-tv'");
        self::assertFalse($this->runs->current($claim));
    }

    public function testAddingAnotherSeasonToAFileDirtiesBothExistingAndNewOwners(): void
    {
        $otherSeason = $this->insertSeason(2);
        $first = $this->insertEpisode($this->season->toString());
        $second = $this->insertEpisode($otherSeason);
        $placement = $this->insertPlacement($this->insertVideo('shared'), 'shared.mkv');
        $this->insertLink($placement, $first);
        $before = $this->connection->fetchAllKeyValue('SELECT season_id, requested_generation FROM catalog_intro_runs');
        $this->observer->insert('video_placement_episode', ['id' => Uuid::v7()->toString(), 'episode_id' => $second, 'placement_id' => $placement, 'sort_order' => 1]);
        $after = $this->connection->fetchAllKeyValue('SELECT season_id, requested_generation FROM catalog_intro_runs');
        self::assertSame((int) $before[$this->season->toString()] + 1, (int) $after[$this->season->toString()]);
        self::assertSame((int) $before[$otherSeason] + 1, (int) $after[$otherSeason]);
    }

    public function testFingerprintWindowsAreBinaryDeduplicatedAndRemovedAfterCompletion(): void
    {
        $claim = $this->runs->claim();
        self::assertNotNull($claim);
        $words = array_fill(0, 1500, 0xffffffff);
        $key = hash('xxh128', 'shared-file-window');
        $window = ['source' => 0, 'offset' => 0, 'step' => 123.0, 'context' => 2000.0, 'version' => 'test', 'key' => $key, 'words' => $words];
        self::assertTrue($this->runs->finish($claim, ['windows' => [$window]], false, []));
        self::assertSame(6000, (int) $this->connection->fetchOne('SELECT scratch_bytes FROM catalog_intro_runs'));
        $resumed = $this->runs->claim();
        self::assertNotNull($resumed);
        self::assertArrayNotHasKey('words', $resumed['state']['windows'][0]);
        self::assertSame($words, $this->runs->loadWindow($resumed, $key));
        $rowVersion = $this->connection->fetchOne('SELECT xmin::text FROM catalog_intro_windows');
        $resumed['state']['windows'][] = [...$window, 'source' => 1];
        self::assertTrue($this->runs->finish($resumed, $resumed['state'], false, []));
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT count(*) FROM catalog_intro_windows'));
        self::assertSame($rowVersion, $this->connection->fetchOne('SELECT xmin::text FROM catalog_intro_windows'));
        self::assertSame(6000, (int) $this->connection->fetchOne('SELECT scratch_bytes FROM catalog_intro_runs'));
        $last = $this->runs->claim();
        self::assertNotNull($last);
        self::assertTrue($this->runs->finish($last, $last['state'], true, []));
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT count(*) FROM catalog_intro_windows'));
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT scratch_bytes FROM catalog_intro_runs'));
    }

    #[DataProvider('seasonSizes')]
    public function testFullLengthSeasonRetainsSmallCursorWithoutRewritingRawWindows(int $episodeCount): void
    {
        $claim = $this->runs->claim();
        self::assertNotNull($claim);
        // Forty-three overlapping windows cover each 45-minute file with 3-minute windows and a 1-minute step.
        $windowCount = $episodeCount * 43;
        $bytes = str_repeat("\xff", 6000);
        $this->connection->executeStatement(<<<'SQL'
INSERT INTO catalog_intro_windows (library_id, season_id, generation, window_key, words)
SELECT :library, :season, :generation, lpad(to_hex(number), 32, '0'), :words
FROM generate_series(0, CAST(:last AS integer)) number
SQL, ['library' => $claim['library'], 'season' => $claim['season'], 'generation' => $claim['generation'], 'words' => $bytes, 'last' => $windowCount - 1], ['words' => ParameterType::BINARY]);
        $this->connection->executeStatement('UPDATE catalog_intro_runs SET scratch_bytes = ?', [$windowCount * 6000]);
        $windows = [];
        for ($index = 0; $index < $windowCount; ++$index) {
            $windows[] = ['source' => intdiv($index, 43), 'offset' => ($index % 43) * 60000, 'step' => 123.0, 'context' => 2000.0, 'version' => 'test', 'anchors' => base64_encode(str_repeat('a', 256)), 'key' => str_pad(dechex($index), 32, '0', STR_PAD_LEFT)];
        }
        $versionBefore = $this->connection->fetchOne('SELECT min(xmin::text) FROM catalog_intro_windows');
        self::assertTrue($this->runs->finish($claim, ['windows' => $windows, 'left' => 0, 'right' => 1], false, []));
        self::assertLessThan($episodeCount * 25000, (int) $this->connection->fetchOne('SELECT octet_length(progress::text) FROM catalog_intro_runs'));
        self::assertSame($windowCount * 6000, (int) $this->connection->fetchOne('SELECT sum(octet_length(words)) FROM catalog_intro_windows'));
        self::assertSame($versionBefore, $this->connection->fetchOne('SELECT min(xmin::text) FROM catalog_intro_windows'));
        $next = $this->runs->claim();
        self::assertNotNull($next);
        self::assertCount($windowCount, $next['state']['windows']);
        self::assertCount(1500, $this->runs->loadWindow($next, $windows[1000]['key']));
    }

    public function testOversizedScratchCanBeTerminatedWithoutRepeatedAutomaticRetries(): void
    {
        $claim = $this->runs->claim();
        self::assertNotNull($claim);
        $this->connection->executeStatement('UPDATE catalog_intro_runs SET scratch_bytes = 268435455');
        try {
            $this->runs->finish($claim, ['windows' => [['key' => hash('xxh128', 'over-budget'), 'words' => [1]]]], false, []);
            self::fail('The scratch budget must refuse the next word.');
        } catch (IntroAnalysisCapacityExceeded $error) {
            self::assertStringContainsString('256 MiB', $error->getMessage());
            $this->runs->release($claim, true);
        }
        self::assertFalse($this->runs->pending());
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT scratch_bytes FROM catalog_intro_runs'));
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT count(*) FROM catalog_intro_windows'));
    }

    public function testSupersessionRemovesTheOldGenerationScratch(): void
    {
        $claim = $this->runs->claim();
        self::assertNotNull($claim);
        $this->runs->finish($claim, ['windows' => [['key' => hash('xxh128', 'superseded'), 'words' => [1, 2, 3]]]], false, []);
        $this->runs->requestSeason($this->library, $this->season);
        $replacement = $this->runs->claim();
        self::assertNotNull($replacement);
        self::assertSame([], $replacement['state']);
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT scratch_bytes FROM catalog_intro_runs'));
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT count(*) FROM catalog_intro_windows'));
    }

    public function testMissingScratchRestartsTheGenerationInsteadOfKeepingAnUnreadableCursor(): void
    {
        $claim = $this->runs->claim();
        self::assertNotNull($claim);
        $key = hash('xxh128', 'lost-window');
        $this->runs->finish($claim, ['windows' => [['key' => $key, 'words' => [1, 2, 3]]]], false, []);
        $this->connection->executeStatement('DELETE FROM catalog_intro_windows');
        $resumed = $this->runs->claim();
        self::assertNotNull($resumed);
        try {
            $this->runs->loadWindow($resumed, $key);
            self::fail('Lost scratch must not be interpreted as an empty audio match.');
        } catch (IntroAnalysisScratchMissing) {
            $this->runs->release($resumed, discardProgress: true);
        }
        self::assertSame('{}', $this->connection->fetchOne('SELECT progress::text FROM catalog_intro_runs'));
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT scratch_bytes FROM catalog_intro_runs'));
        self::assertTrue($this->runs->status($this->library->toString(), $this->season->toString())['pending']);
    }

    public function testDetectorResumesWithTwoDatabaseBackedWindowsAndLoadsOnlyThePair(): void
    {
        $words = [];
        for ($index = 0; $index < 250; ++$index) {
            $words[] = crc32('intro-word-' . $index);
        }
        $extractor = $this->createStub(IntroAudioExtractorInterface::class);
        $extractor->method('extract')->willReturn(new AudioFingerprint($words, 123.0, 0.0, 'test'));
        $detector = new IntroDetector($extractor);
        $sources = [];
        foreach (['first', 'second'] as $file) {
            $sources[] = ['linkId' => Uuid::v7()->toString(), 'episodeId' => Uuid::v7()->toString(), 'fileId' => $file, 'fileHash' => $file, 'path' => '/media/tv/' . $file . '.mkv', 'durationMs' => 180000, 'audioStreamIndex' => 1, 'sourceTimestampOrigin' => 0.0, 'chapters' => []];
        }
        for ($turn = 0; $turn < 2; ++$turn) {
            $claim = $this->runs->claim();
            self::assertNotNull($claim);
            $result = $detector->advance($sources, $claim['state']);
            self::assertFalse($result['complete']);
            $this->runs->finish($claim, $result['state'], false, []);
        }
        self::assertSame(2, (int) $this->connection->fetchOne('SELECT count(*) FROM catalog_intro_windows'));
        $claim = $this->runs->claim();
        self::assertNotNull($claim);
        self::assertArrayNotHasKey('words', $claim['state']['windows'][0]);
        self::assertArrayNotHasKey('words', $claim['state']['windows'][1]);
        $loads = 0;
        $result = $detector->advance($sources, $claim['state'], null, function (array $window) use ($claim, &$loads): array {
            ++$loads;
            return $this->runs->loadWindow($claim, $window['key']);
        });
        self::assertTrue($result['complete']);
        self::assertSame(2, $loads);
        self::assertSame('fingerprint', $result['results'][$sources[0]['linkId']]['source']);
        self::assertSame('fingerprint', $result['results'][$sources[1]['linkId']]['source']);
    }

    #[DataProvider('publicationChanges')]
    public function testPublicationWaitsForPlacementWriterAndRejectsStaleGeneration(string $change): void
    {
        $episode = $this->insertEpisode($this->season->toString());
        $video = $this->insertVideo('original', '{"duration":120}');
        $link = $this->insertLink($this->insertPlacement($video, 'pilot.mkv'), $episode);
        $file = $this->insertIndexedFile('/media/tv/pilot.mkv', 'original');
        $manager = ArtistImportIdentityRace::entityManager($this->connection);
        $decisions = new IntroDecisionStore($manager, $manager->getConnection(), new LibraryFileAvailability(new LibraryFileIndexRepository($manager)));
        $runs = new DbalIntroAnalysisRuns($this->connection, $decisions);
        $baseline = $runs->claim();
        self::assertNotNull($baseline);
        self::assertTrue($runs->finish($baseline, ['version' => 'baseline', 'hashes' => [$link => 'original']], true, [
            $link => ['source' => 'chapter', 'startMs' => 1000, 'endMs' => 2000],
        ]));
        self::assertSame(2000, (int) $this->connection->fetchOne('SELECT end_ms FROM catalog_intro_decisions WHERE link_id = ?', [$link]));
        $runs->requestSeason($this->library, $this->season);
        $claim = $runs->claim();
        self::assertNotNull($claim);
        $writerPid = (int) $this->connection->fetchOne('SELECT pg_backend_pid()');
        $this->connection->beginTransaction();
        if ($change === 'move') {
            $this->connection->fetchOne('SELECT id FROM tv_series WHERE id = ? FOR UPDATE', [$this->series]);
        } else {
            $this->connection->fetchOne('SELECT id FROM library_file_index WHERE id = ? FOR UPDATE', [$file]);
        }
        $process = new Process([PHP_BINARY, dirname(__DIR__) . '/Fixtures/Catalog/intro-publication-race.php', $this->schema, json_encode($claim, JSON_THROW_ON_ERROR), $link]);
        $process->setTimeout(10);
        $waiting = false;
        try {
            $process->start();
            $process->waitUntil(static fn(string $type, string $output): bool => str_contains($output, 'ready'));
            $deadline = microtime(true) + 1;
            do {
                $this->connection->executeQuery('SELECT pg_stat_clear_snapshot()')->free();
                $waiting = (bool) $this->connection->fetchOne(
                    "SELECT EXISTS (SELECT 1 FROM pg_stat_activity WHERE application_name = :name AND wait_event_type = 'Lock' AND CAST(:writer AS integer) = ANY(pg_blocking_pids(pid)))",
                    ['name' => $this->schema . '_publication', 'writer' => $writerPid],
                );
                if ($waiting || !$process->isRunning()) {
                    break;
                }
                usleep(10000);
            } while (microtime(true) < $deadline);
            self::assertTrue($waiting, 'Publication must wait for this uncommitted placement writer.');
            if ($change === 'move') {
                $nextEpisode = $this->insertEpisode($this->insertSeason(2));
                $this->connection->update('video_placement_episode', ['episode_id' => $nextEpisode], ['id' => $link]);
            } else {
                $this->connection->update('library_file_index', ['hash' => 'replacement'], ['id' => $file]);
                $this->connection->update('videos', ['hash' => 'replacement'], ['id' => $video]);
            }
            $this->connection->commit();
            $process->wait();
            self::assertTrue($process->isSuccessful(), $process->getErrorOutput());
            self::assertStringContainsString('"finished":false', $process->getOutput());
        } finally {
            if ($this->connection->isTransactionActive()) {
                $this->connection->rollBack();
            }
            if ($process->isRunning()) {
                $process->stop();
            }
        }
        self::assertSame(2000, (int) $this->observer->fetchOne('SELECT end_ms FROM catalog_intro_decisions WHERE link_id = ?', [$link]));
        $status = $this->observer->fetchAssociative('SELECT requested_generation, completed_generation FROM catalog_intro_runs WHERE library_id = ? AND season_id = ?', [$this->library->toString(), $this->season->toString()]);
        self::assertGreaterThan($claim['generation'], (int) $status['requested_generation']);
        self::assertLessThan((int) $status['requested_generation'], (int) $status['completed_generation']);
        self::assertTrue($runs->status($this->library->toString(), $this->season->toString())['pending']);
    }

    /** @return iterable<string, array{string}> */
    public static function publicationChanges(): iterable
    {
        yield 'placement moves to another season episode' => ['move'];
        yield 'file hash is replaced' => ['replacement'];
    }

    /** @return iterable<string, array{int}> */
    public static function seasonSizes(): iterable
    {
        yield '24 full-length episodes' => [24];
        yield '100 full-length episodes' => [100];
    }

    private function insertSeason(int $number): string
    {
        return $this->insertRow('tv_seasons', ['public_id' => new PublicId()->toString(), 'series_id' => $this->series, 'season_number' => $number]);
    }

    private function insertEpisode(string $season): string
    {
        return $this->insertRow('tv_episodes', [
            'public_id' => new PublicId()->toString(), 'series_id' => $this->series, 'season_id' => $season, 'episode_number' => 1, 'name' => 'Pilot',
        ]);
    }

    private function insertVideo(string $hash, string $probe = '{}'): string
    {
        return $this->insertRow('videos', [
            'public_id' => new PublicId()->toString(), 'path' => '/media/tv/' . $hash . '.mkv', 'hash' => $hash, 'probe' => $probe,
            'created_at' => 'now', 'updated_at' => 'now',
        ]);
    }

    private function insertPlacement(string $video, string $path): string
    {
        return $this->insertRow('video_placements', [
            'public_id' => new PublicId()->toString(), 'library_id' => $this->library->toString(), 'series_id' => $this->series,
            'video_id' => $video, 'relative_path' => $path, 'created_at' => 'now',
        ]);
    }

    private function insertLink(string $placement, string $episode): string
    {
        return $this->insertRow('video_placement_episode', ['placement_id' => $placement, 'episode_id' => $episode, 'sort_order' => 0]);
    }

    private function insertIndexedFile(string $path, string $hash): string
    {
        return $this->insertRow('library_file_index', [
            'library_id' => $this->library->toString(), 'path' => $path, 'hash' => $hash,
            'size' => 100, 'extension' => 'mkv', 'modified_at' => 1, 'discovered_at' => 'now', 'available' => 'true',
        ]);
    }

    /** @param array<string, int|string> $values */
    private function insertRow(string $table, array $values): string
    {
        $id = Uuid::v7()->toString();
        $this->connection->insert($table, ['id' => $id, ...$values]);

        return $id;
    }
}
