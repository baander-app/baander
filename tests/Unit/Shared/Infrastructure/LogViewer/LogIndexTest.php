<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Infrastructure\LogViewer;

use App\Shared\Application\LogViewer\LogQuery;
use App\Shared\Application\Exception\InvalidInputException;
use App\Shared\Infrastructure\LogViewer\LogIndex;
use App\Shared\Infrastructure\LogViewer\LogNormalizer;
use App\Shared\Infrastructure\LogViewer\LogStorageLimitException;
use PHPUnit\Framework\TestCase;

final class LogIndexTest extends TestCase
{
    public function testReplayIdentityPagingFrozenSnapshotAndLiteralSearch(): void
    {
        $index = new LogIndex(':memory:');
        $index->upsertSource(['id' => 'a', 'name' => 'app', 'status' => 'following']);
        $record = (new LogNormalizer())->normalize('foobar %_ .*', ['timestamp' => '2026-11-20T10:00:00Z']);
        $id = $index->append('a', 'boot1', 1, $record, ['offset' => 10]);
        self::assertMatchesRegularExpression('/\A[0-9a-f]{32}\z/', $id);
        self::assertMatchesRegularExpression('/\A[0-9a-f]{32}\z/', LogIndex::sourceId('local:file:/var/log/baander/app.log'));
        self::assertSame($id, $index->append('a', 'boot1', 1, $record));
        $index->append('a', 'boot1', 2, $record);
        foreach (['oo', '%_', '.*', 'f'] as $search) {
            self::assertCount(2, $index->query(new LogQuery(search: $search))['items']);
        }
        $page = $index->query(new LogQuery(limit: 1));
        $index->append('a', 'boot2', 1, $record);
        $next = $index->query(new LogQuery(limit: 1, cursor: $page['nextCursor']));
        self::assertCount(1, $next['items']);
        self::assertNotSame($page['items'][0]['id'], $next['items'][0]['id']);
        self::assertNull($next['nextCursor']);
        self::assertSame(['offset' => 10], $index->checkpoint('a'));
    }
    public function testChangedFilterAndExpiredSnapshotAreRejected(): void
    {
        $index = new LogIndex(':memory:');
        $record = (new LogNormalizer())->normalize('x', ['timestamp' => '2026-11-20T10:00:00Z']);
        $index->append('a', '1', 1, $record);
        $index->append('a', '1', 2, $record);
        $page = $index->query(new LogQuery(limit: 1));
        $index->prune('2026-11-21T00:00:00Z');
        $this->expectException(InvalidInputException::class);
        $index->query(new LogQuery(limit: 1, cursor: $page['nextCursor']));
    }
    public function testFtsCandidatesAndSourceCoverageRemainLiteral(): void
    {
        $index = new LogIndex(':memory:');
        $index->upsertSource(['id' => 'a', 'status' => 'following']);
        $index->upsertSource(['id' => 'b', 'status' => 'unreachable']);
        $record = (new LogNormalizer())->normalize('foobar .*! AbC åäö', ['timestamp' => '2026-11-20T10:00:00Z']);
        $index->append('a', 'boot', 1, $record);
        foreach (['bar', 'AbC', 'åäö', '.*!'] as $search) {
            $page = $index->query(new LogQuery(sources: ['a'], search: $search));
            self::assertCount(1, $page['items']);
            self::assertTrue($page['coverage']['complete']);
        }
        self::assertCount(0, $index->query(new LogQuery(search: 'abc'))['items']);
        self::assertFalse($index->query(new LogQuery(sources: ['missing']))['coverage']['complete']);
    }

    public function testCursorRejectsChangedFiltersAndRetentionBudgetExpiresIt(): void
    {
        $index = new LogIndex(':memory:');
        $record = (new LogNormalizer())->normalize('foobar');
        $index->append('a', '1', 1, $record);
        $index->append('a', '1', 2, $record);
        $page = $index->query(new LogQuery(limit: 1));
        try {
            $index->query(new LogQuery(search: 'foo', cursor: $page['nextCursor']));
            self::fail('Changed filter accepted.');
        } catch (InvalidInputException $exception) {
            self::assertStringContainsString('filters changed', $exception->getMessage());
        }
        self::assertSame(2, $index->pruneToSize(0));
        self::assertCount(0, $index->query(new LogQuery())['items']);
    }

    public function testReadOnlyConnectionReadsWalAndRefusesWrites(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'baander-log-index-');
        try {
            $writer = new LogIndex($path);
            $writer->append('a', '1', 1, (new LogNormalizer())->normalize('visible to readers'));
            $reader = new LogIndex($path, true);
            self::assertCount(1, $reader->query(new LogQuery())['items']);
            $this->expectException(\Exception::class);
            $reader->append('a', '1', 2, (new LogNormalizer())->normalize('denied'));
        } finally {
            unset($reader, $writer);
            foreach ([$path, $path . '-wal', $path . '-shm'] as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
        }
    }
    public function testPhysicalStorageCapIncludesWalAndFullTextIndex(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'baander-log-cap-');
        try {
            $index = new LogIndex($path, maxStorageBytes: 262144);
            $index->upsertSource(['id' => 'a', 'status' => 'healthy']);
            for ($sequence = 1; $sequence <= 6; ++$sequence) {
                $record = (new LogNormalizer())->normalize(str_repeat('retained log message ', 1500));
                $index->append('a', 'boot', $sequence, $record);
                self::assertLessThanOrEqual(262144, $index->storageBytes());
            }
            self::assertNotNull($index->sources()['items'][0]['retainedFrom']);
        } finally {
            unset($index);
            foreach ([$path, $path . '-wal', $path . '-shm'] as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
        }
    }

    public function testBusyReaderPreventsSilentStorageGrowth(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'baander-log-busy-');
        try {
            $index = new LogIndex($path, maxStorageBytes: 262144);
            $index->append('a', 'boot', 1, (new LogNormalizer())->normalize('initial'));
            $reader = new \SQLite3($path, SQLITE3_OPEN_READONLY);
            $reader->exec('BEGIN');
            $reader->querySingle('SELECT COUNT(*) FROM logs');
            try {
                $longRecord = (new LogNormalizer())->normalize(str_repeat('long log entry ', 10000));
                $index->append('a', 'boot', 2, $longRecord);
                self::fail('Blocked reclamation must reject ingestion.');
            } catch (LogStorageLimitException $exception) {
                self::assertStringContainsString('ingestion is suspended', $exception->getMessage());
            }
            $reader->exec('COMMIT');
            $index->pruneToSize(262144);
            self::assertLessThanOrEqual(262144, $index->storageBytes());
        } finally {
            unset($reader, $index);
            foreach ([$path, $path . '-wal', $path . '-shm'] as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
        }
    }
    public function testRegisteredSourceCheckpointAdvancesWithoutRetainingExcludedRecords(): void
    {
        $index = new LogIndex(':memory:');
        $index->upsertSource(['id' => 'gateway', 'status' => 'healthy']);
        $checkpoint = ['timestamp' => '2026-11-20T10:00:00Z', 'boundary' => [str_repeat('f', 32) => 2], 'sequence' => 2];
        $index->saveCheckpoint('gateway', $checkpoint);
        self::assertSame($checkpoint, $index->checkpoint('gateway'));
        self::assertCount(0, $index->query(new LogQuery())['items']);
        $this->expectException(InvalidInputException::class);
        $index->saveCheckpoint('unknown', $checkpoint);
    }
    public function testChannelInventoryIsDistinctSortedAndOnlyRetainedValues(): void
    {
        $index = new LogIndex(':memory:');
        foreach (['worker', 'app', 'worker', '', null, 'expired'] as $sequence => $channel) {
            $record = (new LogNormalizer())->normalize('message', ['timestamp' => $channel === 'expired' ? '2026-11-19T10:00:00Z' : '2026-11-20T10:00:00Z']);
            $record['channel'] = $channel;
            $index->append('a', 'boot', $sequence, $record);
        }
        self::assertSame(['app', 'expired', 'worker'], $index->sources()['channels']);
        $index->prune('2026-11-20T00:00:00Z');
        self::assertSame(['app', 'worker'], $index->sources()['channels']);
    }

    public function testChannelInventoryIncludesEveryDistinctRetainedChannel(): void
    {
        $index = new LogIndex(':memory:');
        for ($sequence = 0; $sequence < 257; ++$sequence) {
            $record = (new LogNormalizer())->normalize('message');
            $record['channel'] = sprintf('channel-%03d', 256 - $sequence);
            $index->append('a', 'boot', $sequence, $record);
        }
        $inventory = $index->sources();
        self::assertCount(257, $inventory['channels']);
        self::assertSame('channel-000', $inventory['channels'][0]);
        self::assertSame('channel-255', $inventory['channels'][255]);
        self::assertSame('channel-256', $inventory['channels'][256]);
    }
    public function testMultipleSelectedChannelsUseInclusiveFiltering(): void
    {
        $index = new LogIndex(':memory:');
        foreach (['app', 'worker', 'gateway', 'worker'] as $sequence => $channel) {
            $record = (new LogNormalizer())->normalize('message');
            $record['channel'] = $channel;
            $index->append('a', 'boot', $sequence, $record);
        }
        $page = $index->query(new LogQuery(channels: ['app', 'worker']));
        self::assertCount(3, $page['items']);
        self::assertSame(['worker', 'worker', 'app'], array_column($page['items'], 'channel'));
        self::assertCount(4, $index->query(new LogQuery())['items']);
        self::assertCount(0, $index->query(new LogQuery(channels: ['missing']))['items']);
    }
    public function testAFileOverBudgetFromFreedPagesCompactsWithoutDeletingRetainedRecords(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'baander-log-vacuum-');
        try {
            $index = new LogIndex($path, maxStorageBytes: 1073741824);
            $index->upsertSource(['id' => 'a', 'status' => 'healthy']);
            foreach ([1, 2, 3] as $sequence) {
                // The bulk lives in the payload column, outside the full-text index, so time
                // retention frees pages that compaction alone can return.
                $record = (new LogNormalizer())->normalize('old record '.$sequence, ['timestamp' => '2026-11-01T10:00:0'.$sequence.'Z']);
                $record['extra'] = ['blob' => str_repeat('x', 40000)];
                $index->append('a', 'boot', $sequence, $record);
            }
            // Time retention removes the old records; the file keeps their pages as free space.
            $index->prune('2026-12-01T00:00:00Z');
            $index->append('a', 'boot', 4, (new LogNormalizer())->normalize('retained record'));
            $bulky = $index->storageBytes();
            // A budget above the live bytes but below the file's high-water must be met by
            // compaction alone, without discarding the retained record.
            $budget = (int) ceil($bulky * 3 / 4);
            $capped = new LogIndex($path, maxStorageBytes: $budget);
            self::assertSame(0, $capped->pruneToSize($budget));
            self::assertCount(1, $capped->query(new LogQuery())['items']);
            self::assertLessThanOrEqual($budget, $capped->storageBytes());
        } finally {
            unset($index, $capped);
            foreach ([$path, $path.'-wal', $path.'-shm'] as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
        }
    }
    public function testAStaleSchemaIndexIsRebuiltFresh(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'baander-log-stale-');
        try {
            $stale = new \SQLite3($path);
            $stale->exec("CREATE TABLE logs (seq INTEGER PRIMARY KEY AUTOINCREMENT, id TEXT NOT NULL UNIQUE, source_id TEXT NOT NULL, generation TEXT NOT NULL, source_sequence INTEGER NOT NULL, timestamp TEXT NOT NULL, level TEXT NOT NULL, channel TEXT, message TEXT NOT NULL, context TEXT NOT NULL, extra TEXT NOT NULL, raw TEXT NOT NULL, correlation_id TEXT, node TEXT, service TEXT, stream TEXT, truncated INTEGER NOT NULL, payload TEXT NOT NULL)");
            $stale->exec("INSERT INTO logs(id,source_id,generation,source_sequence,timestamp,level,message,context,extra,raw,truncated,payload) VALUES ('x','s','g',1,'2026-12-05T10:00:00Z','info','old','{}','{}','old record',0,'{}')");
            $stale->close();
            $index = new LogIndex($path);
            self::assertCount(0, $index->query(new LogQuery())['items'], 'A stale-schema index must be rebuilt from scratch.');
            $index->append('s', 'g', 2, (new LogNormalizer())->normalize('fresh record'));
            $items = $index->query(new LogQuery())['items'];
            self::assertCount(1, $items);
            self::assertSame('fresh record', $items[0]['message']);
            self::assertSame('raw', $items[0]['format']);
        } finally {
            unset($index);
            foreach ([$path, $path.'-wal', $path.'-shm'] as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
        }
    }
    public function testInMemoryTierHoldsRecordsAndCheckpointsUntilTheSpill(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'baander-log-tier-');
        $index = null;
        $restarted = null;
        try {
            $index = new LogIndex($path, false, 1073741824, 524288000);
            $index->upsertSource(['id' => 'a', 'status' => 'following']);
            $index->append('a', 'boot', 1, (new LogNormalizer())->normalize('tier record one', ['timestamp' => '2026-12-05T10:00:01Z']), ['offset' => 10]);
            $index->append('a', 'boot', 2, (new LogNormalizer())->normalize('tier record two', ['timestamp' => '2026-12-05T10:00:02Z']), ['offset' => 20]);
            self::assertSame(['offset' => 20], $index->checkpoint('a'), 'The mirrored checkpoint leads between spills.');
            self::assertCount(2, $index->query(new LogQuery())['items']);
            self::assertGreaterThan(0, $index->hotStorageBytes());
            $reader = new \SQLite3($path, SQLITE3_OPEN_READONLY);
            self::assertSame(0, (int) $reader->querySingle('SELECT COUNT(*) FROM logs'), 'Records stay off the disk store while the tier fits.');
            $reader->close();
            // A restart empties the tier: the durable store carries neither the records nor their
            // checkpoints, so collection resumes from the last spilled position and re-reads.
            unset($index);
            $restarted = new LogIndex($path, false, 1073741824, 524288000);
            self::assertNull($restarted->checkpoint('a'));
            self::assertCount(0, $restarted->query(new LogQuery())['items']);
        } finally {
            unset($index, $restarted);
            foreach ([$path, $path.'-wal', $path.'-shm'] as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
        }
    }
    public function testTheRetentionSweepSpillsOldestRecordsWithTheirCheckpoints(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'baander-log-spill-');
        $index = null;
        $restarted = null;
        try {
            $index = new LogIndex($path, false, 1073741824, 1);
            $index->upsertSource(['id' => 'a', 'status' => 'following']);
            foreach ([1 => 'one', 2 => 'two', 3 => 'three'] as $sequence => $word) {
                self::appendSpillable($index, $sequence, 'spill record '.$word, '2026-12-05T10:00:0'.$sequence.'Z', ['offset' => $sequence * 10]);
            }
            $index->compact();
            $reader = new \SQLite3($path, SQLITE3_OPEN_READONLY);
            self::assertSame(3, (int) $reader->querySingle('SELECT COUNT(*) FROM logs'));
            self::assertSame(1, (int) $reader->querySingle('SELECT MIN(hot_seq) FROM logs'), 'Spilled records carry the in-memory sequence they held.');
            $reader->close();
            self::assertCount(3, $index->query(new LogQuery())['items'], 'The merged walk sees the spilled records.');
            unset($index);
            $restarted = new LogIndex($path);
            self::assertSame(['offset' => 30], $restarted->checkpoint('a'), 'The spill flushes the mirrored checkpoints with the batch.');
            self::assertCount(3, $restarted->query(new LogQuery())['items']);
        } finally {
            unset($index, $restarted);
            foreach ([$path, $path.'-wal', $path.'-shm'] as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
        }
    }
    public function testTheInMemoryTierRefusesRecordsPastItsBudgetUntilASpillMakesRoom(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'baander-log-tier-budget-');
        $index = null;
        try {
            $budget = 262144;
            $index = new LogIndex($path, false, 1073741824, $budget);
            $index->upsertSource(['id' => 'a', 'status' => 'following']);
            $record = static function (int $sequence): array {
                $text = str_repeat(sprintf('tier budget %05d ', $sequence), 64);
                $timestamp = (new \DateTimeImmutable('2026-12-13T12:00:00Z'))->modify('+'.$sequence.' seconds')->format('Y-m-d\TH:i:s\Z');

                return (new LogNormalizer())->normalize($text, ['timestamp' => $timestamp]);
            };
            $accepted = 0;
            $refusal = null;
            for ($sequence = 1; $sequence <= 2000 && null === $refusal; ++$sequence) {
                try {
                    $index->append('a', 'boot', $sequence, $record($sequence), ['offset' => $sequence]);
                    $accepted = $sequence;
                } catch (LogStorageLimitException $exception) {
                    $refusal = $exception;
                }
            }
            self::assertNotNull($refusal, 'Ingestion pauses once the in-memory tier is over its budget.');
            self::assertStringContainsString('ingestion is suspended', $refusal->getMessage());
            self::assertLessThan(2 * $budget, $index->hotStorageBytes(), 'The tier holds its budget plus the one record that crossed it.');
            self::assertSame(['offset' => $accepted], $index->checkpoint('a'), 'The refused record leaves the checkpoint on the last accepted one, so collection reads it again.');
            self::assertCount($accepted, $index->query(new LogQuery(limit: 500))['items']);
            $index->compact();
            $index->append('a', 'boot', $accepted + 1, $record($accepted + 1), ['offset' => $accepted + 1]);
            self::assertSame(['offset' => $accepted + 1], $index->checkpoint('a'), 'The spill makes room and collection resumes.');
            self::assertCount($accepted + 1, $index->query(new LogQuery(limit: 500))['items']);
        } finally {
            unset($index);
            foreach ([$path, $path.'-wal', $path.'-shm'] as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
        }
    }
    public function testEverySpillReadmitsASteadyShareOfTheInMemoryTier(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'baander-log-tier-sweeps-');
        $index = null;
        try {
            $index = new LogIndex($path, false, 1073741824, 524288);
            $index->upsertSource(['id' => 'a', 'status' => 'following']);
            $sequence = 0;
            $acceptedPerSweep = [];
            for ($sweep = 0; $sweep < 8; ++$sweep) {
                $acceptedPerSweep[] = self::fillTier($index, $sequence, '2026-12-13');
                $index->compact();
            }
            $afterFirstSpill = array_slice($acceptedPerSweep, 1);
            // A spill leaves three quarters of the budget, so a steady share is about a quarter of
            // the first fill, less the pages the deleted rows leave partly filled.
            self::assertGreaterThan(intdiv($acceptedPerSweep[0], 5), min($afterFirstSpill), 'Records accepted per sweep: '.implode(', ', $acceptedPerSweep));
        } finally {
            unset($index);
            foreach ([$path, $path.'-wal', $path.'-shm'] as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
        }
    }
    public function testPruningTheInMemoryTierFreesItsFullTextPages(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'baander-log-tier-prune-');
        $index = null;
        try {
            $index = new LogIndex($path, false, 1073741824, 524288);
            $index->upsertSource(['id' => 'a', 'status' => 'following']);
            $sequence = 0;
            $expired = self::fillTier($index, $sequence, '2026-11-01');
            self::assertSame($expired, $index->prune('2026-12-01T00:00:00Z'));
            self::assertGreaterThan(intdiv($expired * 3, 4), self::fillTier($index, $sequence, '2026-12-13'), 'A tier the prune emptied admits about as much as a new one.');
        } finally {
            unset($index);
            foreach ([$path, $path.'-wal', $path.'-shm'] as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
        }
    }
    public function testTheTiersTimeRetentionRunsWhileTheDiskPruneThrows(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'baander-log-tier-retention-');
        $index = null;
        try {
            // One reclamation pass drops at most four blocks, and this store holds about twenty, so
            // it fails the disk part of the first prune.
            $seed = new LogIndex($path, maxStorageBytes: 16777216);
            for ($sequence = 1; $sequence <= 1200; ++$sequence) {
                $entry = str_repeat(sprintf('entry-%04d ', $sequence), 200);
                $seed->append('seed', 'boot', $sequence, (new LogNormalizer())->normalize($entry, ['timestamp' => '2026-12-13T12:00:00Z']));
            }
            unset($seed);
            $index = new LogIndex($path, false, 1048576, 262144);
            $index->upsertSource(['id' => 'a', 'status' => 'following']);
            $index->append('a', 'boot', 1, (new LogNormalizer())->normalize('expired tier record', ['timestamp' => '2026-11-01T12:00:00Z']), ['offset' => 1]);
            $index->append('a', 'boot', 2, (new LogNormalizer())->normalize('retained tier record', ['timestamp' => '2026-12-14T12:00:00Z']), ['offset' => 2]);
            try {
                $index->prune('2026-12-01T00:00:00Z');
                self::fail('A disk store the bounded pass cannot reclaim fails the prune.');
            } catch (LogStorageLimitException $exception) {
                self::assertStringContainsString('ingestion is suspended', $exception->getMessage());
            }
            self::assertCount(0, $index->query(new LogQuery(search: 'expired tier record'))['items'], 'The tier drops its expired records whether or not the disk prune threw.');
            self::assertCount(1, $index->query(new LogQuery(search: 'retained tier record'))['items']);
        } finally {
            unset($index);
            foreach ([$path, $path.'-wal', $path.'-shm'] as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
        }
    }
    public function testASpillWaitsWhileTheDiskIsOverItsBudget(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'baander-log-tier-busy-');
        $index = null;
        $reader = null;
        try {
            $budget = 524288;
            $index = new LogIndex($path, false, $budget, 262144);
            $index->upsertSource(['id' => 'a', 'status' => 'following']);
            $sequence = 0;
            self::fillTier($index, $sequence, '2026-12-13');
            // A reader's open snapshot blocks every WAL reclamation, so nothing the spills write
            // can leave the disk store while it holds.
            $reader = new \SQLite3($path, SQLITE3_OPEN_READONLY);
            $reader->exec('BEGIN');
            $reader->querySingle('SELECT COUNT(*) FROM logs');
            $storage = [];
            for ($sweep = 0; $sweep < 5; ++$sweep) {
                self::sweep($index);
                $storage[] = $index->storageBytes();
                self::fillTier($index, $sequence, '2026-12-13');
            }
            $crossing = array_find_key($storage, static fn (int $bytes): bool => $bytes > $budget);
            self::assertIsInt($crossing, 'A spill carried the disk store past its budget: '.implode(', ', $storage));
            $sinceCrossing = array_slice($storage, $crossing);
            self::assertLessThanOrEqual($storage[$crossing], max($sinceCrossing), 'No spill runs while the disk store is over its budget: '.implode(', ', $storage));
            self::assertLessThan(2 * 262144, $index->hotStorageBytes(), 'The full tier refuses records instead of growing.');
            $reader->exec('COMMIT');
            $reader->close();
            $reader = null;
            $readmitted = 0;
            for ($sweep = 0; $sweep < 3 && 0 === $readmitted; ++$sweep) {
                self::sweep($index);
                $readmitted = self::fillTier($index, $sequence, '2026-12-13');
            }
            self::assertGreaterThan(0, $readmitted, 'The tier admits records again once the disk store has room.');
        } finally {
            $reader?->close();
            unset($index);
            foreach ([$path, $path.'-wal', $path.'-shm'] as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
        }
    }
    public function testAFinalCollectionWritesPastTheInMemoryBudgetOnlyWhileItRuns(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'baander-log-tier-final-');
        $index = null;
        try {
            $index = new LogIndex($path, false, 1073741824, 262144);
            $index->upsertSource(['id' => 'a', 'status' => 'following']);
            $sequence = 0;
            $filled = self::fillTier($index, $sequence, '2026-12-13');
            $final = $sequence + 1;
            $record = (new LogNormalizer())->normalize('worker retiring', ['timestamp' => '2026-12-13T23:00:00Z']);
            $index->pastMemoryBudget(static fn (): string => $index->append('a', 'boot', $final, $record, ['offset' => $final]));
            self::assertSame(['offset' => $final], $index->checkpoint('a'), 'A full tier does not refuse a final collection.');
            $sequence = $final;
            self::assertLessThan(intdiv($filled, 10), self::fillTier($index, $sequence, '2026-12-13'), 'The budget applies again once the final collection returns.');
        } finally {
            unset($index);
            foreach ([$path, $path.'-wal', $path.'-shm'] as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
        }
    }
    public function testACompactWithoutNewRecordsSpillsNothing(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'baander-log-tier-idle-');
        $index = null;
        try {
            $index = new LogIndex($path, false, 1073741824, 262144);
            $index->upsertSource(['id' => 'a', 'status' => 'following']);
            $sequence = 0;
            $filled = self::fillTier($index, $sequence, '2026-12-13');
            $index->compact();
            $spilled = self::diskRows($path);
            self::assertGreaterThan(0, $spilled, 'A full tier spills.');
            self::assertLessThan($filled, $spilled, 'A spill keeps three quarters of the tier in memory.');
            // The spill freed pages the tier's page count still includes; only live pages count.
            $index->compact();
            self::assertSame($spilled, self::diskRows($path), 'A tier within its budget keeps its records in memory.');
            self::assertCount($filled, $index->query(new LogQuery(limit: 500))['items']);
        } finally {
            unset($index);
            foreach ([$path, $path.'-wal', $path.'-shm'] as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
        }
    }
    public function testTheTiersFootprintLevelsOffOverFillAndCompactCycles(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'baander-log-tier-footprint-');
        $index = null;
        try {
            $budget = 1048576;
            $index = new LogIndex($path, false, 1073741824, $budget);
            $index->upsertSource(['id' => 'a', 'status' => 'following']);
            $sequence = 0;
            $footprints = [];
            for ($cycle = 0; $cycle < 10; ++$cycle) {
                self::fillTier($index, $sequence, '2026-12-13');
                $index->compact();
                $footprints[] = $index->hotStorageBytes();
            }
            // The full-text merge after a spill rewrites the segments it merges before it frees
            // them, so the high-water mark sits above the budget by at most one 2048-page pass.
            self::assertLessThanOrEqual($budget + 65536 + 2048 * 4096, max($footprints), 'Footprints: '.implode(', ', $footprints));
            self::assertLessThanOrEqual($footprints[4] + 8 * 4096, end($footprints), 'Once settled, later cycles reuse the freed pages: '.implode(', ', $footprints));
        } finally {
            unset($index);
            foreach ([$path, $path.'-wal', $path.'-shm'] as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
        }
    }
    public function testAPartialSpillCarriesTheCheckpointOfItsLastRecord(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'baander-log-tier-partial-');
        $index = null;
        try {
            $index = new LogIndex($path, false, 1073741824, 262144);
            $index->upsertSource(['id' => 'a', 'status' => 'following']);
            $sequence = 0;
            $filled = self::fillTier($index, $sequence, '2026-12-13');
            $index->compact();
            self::assertLessThan($filled, self::diskRows($path), 'The spill leaves records in memory.');
            $index = null;
            self::assertSpilledThroughCheckpoint($path, 'a');
        } finally {
            unset($index);
            foreach ([$path, $path.'-wal', $path.'-shm'] as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
        }
    }
    public function testASpillKeepsEachSourcesCheckpointBehindItsOwnRecords(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'baander-log-tier-sources-');
        $index = null;
        try {
            $index = new LogIndex($path, false, 1073741824, 262144);
            $index->upsertSource(['id' => 'a', 'status' => 'following']);
            $index->upsertSource(['id' => 'b', 'status' => 'following']);
            // Source b arrives alongside a with records an hour older, so the oldest records in
            // the tier are not the earliest arrivals.
            $starts = ['a' => '2026-12-13T13:00:00Z', 'b' => '2026-12-13T12:00:00Z'];
            $refused = false;
            for ($sequence = 1; $sequence <= 10000 && !$refused; ++$sequence) {
                foreach ($starts as $source => $start) {
                    try {
                        $index->append($source, 'boot', $sequence, self::requestLine($sequence, $start), ['offset' => $sequence]);
                    } catch (LogStorageLimitException) {
                        $refused = true;
                        break;
                    }
                }
            }
            self::assertTrue($refused, 'The two sources fill the tier.');
            $index->compact();
            $index = null;
            self::assertSpilledThroughCheckpoint($path, 'a');
            self::assertSpilledThroughCheckpoint($path, 'b');
        } finally {
            unset($index);
            foreach ([$path, $path.'-wal', $path.'-shm'] as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
        }
    }
    public function testASourceSpillsAheadOfItsTurnWithoutTheOthersCheckpoints(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'baander-log-spill-source-');
        $index = null;
        $restarted = null;
        try {
            $index = new LogIndex($path, false, 1073741824, 524288000);
            foreach (['stays', 'leaves'] as $source) {
                $index->upsertSource(['id' => $source, 'status' => 'following']);
            }
            $append = static fn (LogIndex $store, string $source, int $sequence): string => $store->append($source, 'boot', $sequence, new LogNormalizer()->normalize($source.' '.$sequence, ['timestamp' => sprintf('2026-12-24T10:00:%02dZ', $sequence)]), ['offset' => $sequence * 10]);
            foreach (['stays', 'leaves', 'stays', 'leaves'] as $position => $source) {
                $append($index, $source, $position + 1);
            }
            $walk = $index->query(new LogQuery(limit: 1, order: 'asc'));
            self::assertTrue($index->inMemory('leaves'));

            self::assertFalse($index->spillSources(['leaves']), 'One transaction holds all of them.');

            self::assertFalse($index->inMemory('leaves'));
            self::assertTrue($index->inMemory('stays'));
            self::assertSame(['offset' => 40], $index->checkpoint('leaves'));
            $append($index, 'stays', 5);
            $seen = array_column($walk['items'], 'message');
            while (null !== $walk['nextCursor']) {
                $walk = $index->query(new LogQuery(limit: 1, cursor: $walk['nextCursor'], order: 'asc'));
                array_push($seen, ...array_column($walk['items'], 'message'));
            }
            self::assertSame(['stays 1', 'leaves 2', 'stays 3', 'leaves 4'], $seen, 'A walk begun before the spill delivers each record once and none that arrived after it.');

            unset($index);
            $restarted = new LogIndex($path, false, 1073741824, 524288000);
            self::assertSame(['offset' => 40], $restarted->checkpoint('leaves'));
            self::assertNull($restarted->checkpoint('stays'), 'What only the tier held is read again from its start.');
            $append($restarted, 'stays', 1);
            self::assertSame(['stays 1', 'leaves 2', 'leaves 4'], array_column($restarted->query(new LogQuery(order: 'asc'))['items'], 'message'));
        } finally {
            unset($index, $restarted);
            self::removeStore($path);
        }
    }

    public function testASourceLargerThanOneSpillLeavesInSeveralWithItsCheckpointBehindEach(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'baander-log-spill-source-parts-');
        $index = null;
        try {
            $index = new LogIndex($path, false, 1073741824, 16777216);
            foreach (['stays', 'leaves'] as $source) {
                $index->upsertSource(['id' => $source, 'status' => 'following']);
            }
            for ($sequence = 1; $sequence <= 1200; ++$sequence) {
                foreach (['stays', 'leaves'] as $source) {
                    $index->append($source, 'boot', $sequence, self::requestLine($sequence, '2026-12-24T10:00:00Z'), ['offset' => $sequence]);
                }
            }
            self::assertTrue($index->spillSources(['leaves']));
            $spilled = self::diskRows($path);
            self::assertGreaterThan(0, $spilled);
            self::assertLessThan(1200, $spilled);
            $reader = new \SQLite3($path, SQLITE3_OPEN_READONLY);
            self::assertSame(['offset' => $spilled], json_decode((string) $reader->querySingle("SELECT checkpoint FROM sources WHERE id='leaves'"), true));
            self::assertNull($reader->querySingle("SELECT checkpoint FROM sources WHERE id='stays'"));
            $reader->close();
            for ($part = 0; $part < 20 && $index->inMemory('leaves'); ++$part) {
                $index->spillSources(['leaves']);
            }
            self::assertFalse($index->inMemory('leaves'));
            self::assertSame(1200, self::diskRows($path));
        } finally {
            unset($index);
            self::removeStore($path);
        }
    }

    public function testACursorFromBeforeARestartIsRefusedBecauseTheTierNumbersItsRecordsAnew(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'baander-log-restart-cursor-');
        $index = null;
        try {
            $index = new LogIndex($path, false, 1073741824, 524288000);
            $index->upsertSource(['id' => 'a', 'status' => 'following']);
            foreach ([1, 2, 3] as $sequence) {
                $index->append('a', 'boot', $sequence, new LogNormalizer()->normalize('line '.$sequence, ['timestamp' => sprintf('2026-12-24T10:00:0%dZ', $sequence)]));
            }
            $cursor = $index->query(new LogQuery(limit: 1, order: 'asc'))['nextCursor'];
            self::assertCount(1, $index->query(new LogQuery(limit: 1, cursor: $cursor, order: 'asc'))['items']);
            unset($index);
            $index = new LogIndex($path, false, 1073741824, 524288000);

            $this->expectException(InvalidInputException::class);
            $index->query(new LogQuery(limit: 1, cursor: $cursor, order: 'asc'));
        } finally {
            unset($index);
            self::removeStore($path);
        }
    }

    public function testACollectorsEarlierCopyOfARowDoesNotSetItsRetentionBoundaryBack(): void
    {
        $index = new LogIndex(':memory:');
        $index->upsertSource(['id' => 'a', 'status' => 'following']);
        foreach (['2026-12-01T10:00:00Z', '2026-12-24T10:00:00Z'] as $sequence => $timestamp) {
            $index->append('a', 'boot', $sequence, new LogNormalizer()->normalize('line '.$sequence, ['timestamp' => $timestamp]));
        }
        $index->prune('2026-12-02T00:00:00Z');
        $before = $index->sourceRows()['a'];
        self::assertStringStartsWith('2026-12-24', $before['retainedFrom']);

        $index->upsertSource([...$before, 'retainedFrom' => '2026-12-01T10:00:00.000000Z', 'status' => 'gap']);

        self::assertSame([$before['retainedFrom'], 'gap'], [$index->sourceRows()['a']['retainedFrom'], $index->sourceRows()['a']['status']]);
    }

    public function testASpillBehindASourceThatLeftEarlierHidesNoneOfItsRecords(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'baander-log-spill-order-');
        $index = null;
        try {
            // Every record is a block of its own, and any record fills the tier.
            $index = new LogIndex($path, false, 1073741824, 1);
            foreach (['a', 'leaves'] as $source) {
                $index->upsertSource(['id' => $source, 'status' => 'following']);
            }
            self::appendSpillable($index, 1, 'first', '2026-12-24T10:00:01Z');
            $index->pastMemoryBudget(static fn (): string => $index->append('leaves', 'boot', 1, new LogNormalizer()->normalize('last arrival', ['timestamp' => '2026-12-24T10:00:02Z'])));
            self::assertFalse($index->spillSources(['leaves']));
            $index->compact();
            self::assertSame(2, self::diskRows($path));
            self::assertSame(['first', 'last arrival'], array_column($index->query(new LogQuery(order: 'asc'))['items'], 'message'));
        } finally {
            unset($index);
            self::removeStore($path);
        }
    }

    public function testAnArchiveMemberCompletedInMemoryStaysIncompleteOnDiskUntilItsRecordsSpill(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'baander-log-tier-archive-');
        $index = null;
        $restarted = null;
        try {
            $index = new LogIndex($path, false, 1073741824, 262144);
            $index->upsertSource(['id' => 'member', 'status' => 'catching_up']);
            $index->upsertSource(['id' => 'a', 'status' => 'following']);
            $reading = ['generation' => 'archive', 'complete' => false];
            // The collector reads a member from its first record on every pass, and the full tier
            // refuses this one part-way.
            $accepted = 0;
            try {
                for ($sequence = 1; $sequence <= 10000; ++$sequence) {
                    $index->append('member', 'archive', $sequence, self::requestLine($sequence, '2026-12-13T12:00:00Z'), $reading);
                    $accepted = $sequence;
                }
                self::fail('The in-memory tier never reached its budget.');
            } catch (LogStorageLimitException) {
            }
            $index->compact();
            // The next pass replays what the tier and the disk store hold and completes the member.
            $last = $accepted + 20;
            for ($sequence = 1; $sequence <= $last; ++$sequence) {
                $index->append('member', 'archive', $sequence, self::requestLine($sequence, '2026-12-13T12:00:00Z'), $reading);
            }
            $index->append('member', 'archive', $last, self::requestLine($last, '2026-12-13T12:00:00Z'), ['generation' => 'archive', 'complete' => true]);
            self::assertTrue($index->checkpoint('member')['complete']);
            // Another source fills the tier, and the next spill takes only the member's earliest
            // records.
            $sequence = 0;
            self::fillTier($index, $sequence, '2026-12-14');
            $index->compact();
            $index = null;
            $restarted = new LogIndex($path, false, 1073741824, 262144);
            self::assertFalse($restarted->checkpoint('member')['complete'] ?? false, 'A restart reads the member again, because some of its records never reached disk.');
        } finally {
            unset($index, $restarted);
            foreach ([$path, $path.'-wal', $path.'-shm'] as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
        }
    }
    public function testTimeRetentionTakesARecordsCheckpointWithIt(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'baander-log-tier-expiry-');
        $index = null;
        try {
            $index = new LogIndex($path, false, 1073741824, 262144);
            $index->upsertSource(['id' => 'a', 'status' => 'following']);
            $index->append('a', 'boot', 1, (new LogNormalizer())->normalize('expired tier record', ['timestamp' => '2026-11-01T12:00:00Z']), ['offset' => 1]);
            $index->append('a', 'boot', 2, (new LogNormalizer())->normalize('retained tier record', ['timestamp' => '2026-12-14T12:00:00Z']), ['offset' => 2]);
            $index->prune('2026-12-01T00:00:00Z');
            $tier = (new \ReflectionProperty(LogIndex::class, 'hot'))->getValue($index);
            self::assertInstanceOf(\SQLite3::class, $tier);
            self::assertSame('{"offset":2}', $tier->querySingle('SELECT group_concat(checkpoint) FROM record_checkpoints'));
        } finally {
            unset($index);
            foreach ([$path, $path.'-wal', $path.'-shm'] as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
        }
    }
    public function testAMergedWalkKeepsUndeliveredRecordsVisibleAcrossASpill(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'baander-log-walk-');
        $index = null;
        try {
            $index = new LogIndex($path, false, 1073741824, 1);
            $index->upsertSource(['id' => 'a', 'status' => 'following']);
            $ids = [];
            foreach ([1, 2, 3, 4] as $sequence) {
                $ids[$sequence] = self::appendSpillable($index, $sequence, 'pinned record '.$sequence, '2026-12-05T10:00:0'.$sequence.'Z', ['offset' => $sequence * 10]);
            }
            $page = $index->query(new LogQuery(limit: 2));
            self::assertSame([$ids[4], $ids[3]], array_column($page['items'], 'id'));
            $late = self::appendSpillable($index, 5, 'post snapshot arrival', '2026-12-05T10:05:00Z');
            $index->compact();
            self::assertSame(5, self::diskRows($path), 'The compact spilled every record mid-walk.');
            $next = $index->query(new LogQuery(limit: 2, cursor: $page['nextCursor']));
            self::assertSame([$ids[2], $ids[1]], array_column($next['items'], 'id'), 'Records spilled mid-walk stay visible through the merged position.');
            self::assertNull($next['nextCursor']);
            $fresh = $index->query(new LogQuery());
            self::assertCount(5, $fresh['items']);
            self::assertContains($late, array_column($fresh['items'], 'id'), 'A fresh walk sees the post-snapshot arrival.');
        } finally {
            unset($index);
            foreach ([$path, $path.'-wal', $path.'-shm'] as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
        }
    }
    public function testAReplayedRecordAlreadyRetainedOnDiskDoesNotDuplicate(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'baander-log-replay-');
        $index = null;
        try {
            $index = new LogIndex($path, false, 1073741824, 1);
            $index->upsertSource(['id' => 'a', 'status' => 'following']);
            $id = self::appendSpillable($index, 1, 'replayed record', '2026-12-05T10:00:01Z', ['offset' => 10]);
            $index->compact();
            self::assertSame(1, self::diskRows($path), 'The compact spilled the record.');
            self::assertSame($id, self::appendSpillable($index, 1, 'replayed record', '2026-12-05T10:00:01Z', ['offset' => 10]), 'A replay keeps its identity.');
            self::assertCount(1, $index->query(new LogQuery())['items'], 'The tier holds no second copy of a retained record.');
        } finally {
            unset($index);
            foreach ([$path, $path.'-wal', $path.'-shm'] as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
        }
    }
    public function testUnderBudgetPruningLeavesActiveReaderAndRetainedRecordsUntouched(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'baander-log-under-budget-');
        try {
            $index = new LogIndex($path);
            $index->append('a', 'boot', 1, (new LogNormalizer())->normalize('before reader'));
            $reader = new \SQLite3($path, SQLITE3_OPEN_READONLY);
            $reader->exec('BEGIN');
            self::assertSame(1, $reader->querySingle('SELECT COUNT(*) FROM logs'));
            $index->append('a', 'boot', 2, (new LogNormalizer())->normalize('after reader'));
            $bytes = $index->storageBytes();
            self::assertLessThan(1073741824, $bytes);
            self::assertSame(0, $index->pruneToSize(1073741824));
            self::assertSame($bytes, $index->storageBytes());
            self::assertSame(1, $reader->querySingle('SELECT COUNT(*) FROM logs'));
            $reader->exec('COMMIT');
            self::assertCount(2, $index->query(new LogQuery())['items']);
        } finally {
            unset($reader, $index);
            foreach ([$path, $path . '-wal', $path . '-shm'] as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
        }
    }
    public function testOverBudgetAppendsPauseBetweenBoundedReclamationPasses(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'baander-log-bounded-');
        try {
            $writer = new LogIndex($path, maxStorageBytes: 16777216);
            for ($sequence = 0; $sequence < 400; ++$sequence) {
                $normalizer = new LogNormalizer();
                $entry = str_repeat(sprintf('entry-%04d ', $sequence), 200);
                $writer->append('a', 'boot', $sequence, $normalizer->normalize($entry));
            }
            unset($writer);
            $index = new LogIndex($path, maxStorageBytes: 262144);
            $newRecord = (new LogNormalizer())->normalize('must wait for reclamation');
            try {
                $index->append('a', 'boot', 401, $newRecord);
                self::fail('The first bounded pass should leave collection paused.');
            } catch (LogStorageLimitException $exception) {
                self::assertStringContainsString('ingestion is suspended', $exception->getMessage());
            }
            $remaining = count($index->query(new LogQuery(limit: 500))['items']);
            self::assertGreaterThanOrEqual(144, $remaining);
            self::assertLessThan(400, $remaining);
            for ($attempt = 0; $attempt < 3; ++$attempt) {
                try {
                    $index->append('a', 'boot', 401, $newRecord);
                    self::fail('The cooldown must reject appends while over budget.');
                } catch (LogStorageLimitException $exception) {
                    self::assertStringContainsString('bounded reclamation is pending', $exception->getMessage());
                }
            }
            self::assertCount($remaining, $index->query(new LogQuery(limit: 500))['items']);
            for ($pass = 0; $pass < 100 && $index->storageBytes() > 262144; ++$pass) {
                try {
                    $index->pruneToSize(262144);
                } catch (LogStorageLimitException $exception) {
                    self::assertStringContainsString('ingestion is suspended', $exception->getMessage());
                }
            }
            self::assertLessThanOrEqual(262144, $index->storageBytes());
            $id = $index->append('a', 'boot', 401, $newRecord);
            self::assertSame('must wait for reclamation', $index->detail($id)['message']);
            self::assertLessThanOrEqual(262144, $index->storageBytes());
        } finally {
            unset($index, $writer);
            foreach ([$path, $path . '-wal', $path . '-shm'] as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
        }
    }
    public function testATierPastSevenEighthsOfItsBudgetSpillsBeforeItRefuses(): void
    {
        $measured = tempnam(sys_get_temp_dir(), 'baander-log-tier-measure-');
        $path = tempnam(sys_get_temp_dir(), 'baander-log-tier-early-');
        $probe = null;
        $index = null;
        try {
            // The same records fill two tiers alike, so one of them measures what the budget holds.
            $probe = new LogIndex($measured, false, 1073741824, 262144);
            $probe->upsertSource(['id' => 'a', 'status' => 'following']);
            $sequence = 0;
            $capacity = self::fillTier($probe, $sequence, '2026-12-13');
            $probe = null;
            $index = new LogIndex($path, false, 1073741824, 262144);
            $index->upsertSource(['id' => 'a', 'status' => 'following']);
            // One record short of the refusal, the tier is still within its budget.
            for ($sequence = 1; $sequence < $capacity; ++$sequence) {
                $index->append('a', 'boot', $sequence, self::requestLine($sequence, '2026-12-13T12:00:00Z'), ['offset' => $sequence]);
            }
            $index->compact();
            self::assertGreaterThan(0, self::diskRows($path), 'A sweep spills a tier past seven eighths of its budget before the tier refuses a record.');
            $sequence = $capacity - 1;
            self::assertGreaterThan(intdiv($capacity, 8), self::fillTier($index, $sequence, '2026-12-13'), 'The spill leaves room for more than an eighth of the budget.');
        } finally {
            unset($probe, $index);
            foreach ([$measured, $path] as $database) {
                foreach ([$database, $database.'-wal', $database.'-shm'] as $file) {
                    if (is_file($file)) {
                        unlink($file);
                    }
                }
            }
        }
    }
    public function testAFinalCollectionWritesPastTheInMemoryBudgetOnlyUpToItsHeadroom(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'baander-log-tier-headroom-');
        $index = null;
        try {
            $index = new LogIndex($path, false, 1073741824, 262144, 65536);
            $index->upsertSource(['id' => 'a', 'status' => 'following']);
            $sequence = 0;
            $filled = self::fillTier($index, $sequence, '2026-12-13');
            $accepted = 0;
            try {
                $index->pastMemoryBudget(static function () use ($index, &$sequence, &$accepted): void {
                    while ($accepted < 10000) {
                        $next = $sequence + 1;
                        $index->append('a', 'boot', $next, self::requestLine($next, '2026-12-13T12:00:00Z'), ['offset' => $next]);
                        $sequence = $next;
                        ++$accepted;
                    }
                });
                self::fail('A final collection is refused past its headroom.');
            } catch (LogStorageLimitException $refusal) {
                self::assertStringContainsString('final collection exceeded the in-memory headroom', $refusal->getMessage());
            }
            self::assertGreaterThan(0, $accepted, 'A full tier admits a final collection.');
            self::assertLessThan(intdiv($filled, 2), $accepted, 'A quarter of the budget as headroom admits about a quarter as many records as the budget.');
            self::assertSame(['offset' => $sequence], $index->checkpoint('a'), 'The refused record leaves the checkpoint on the last accepted one.');
        } finally {
            unset($index);
            foreach ([$path, $path.'-wal', $path.'-shm'] as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
        }
    }
    public function testASpillThatTakesNoneOfASourcesRecordsKeepsItsDiskCheckpoint(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'baander-log-tier-untouched-');
        $index = null;
        $restarted = null;
        try {
            $index = new LogIndex($path, false, 1073741824, 262144);
            $index->upsertSource(['id' => 'a', 'status' => 'following']);
            $index->upsertSource(['id' => 'b', 'status' => 'following']);
            // b's first record arrives before a fills the tier, so the first spill takes it.
            $index->append('b', 'boot', 1, self::requestLine(1, '2026-12-13T11:00:00Z'), ['offset' => 1]);
            $sequence = 0;
            self::fillTier($index, $sequence, '2026-12-13');
            $index->compact();
            // b's next record arrives after the records the tier still holds, so the second spill,
            // which takes about a quarter of the tier, leaves it in memory.
            $index->append('b', 'boot', 2, self::requestLine(2, '2026-12-13T11:00:00Z'), ['offset' => 2]);
            self::fillTier($index, $sequence, '2026-12-13');
            $index->compact();
            $tier = (new \ReflectionProperty(LogIndex::class, 'hot'))->getValue($index);
            self::assertInstanceOf(\SQLite3::class, $tier);
            self::assertSame(1, (int) $tier->querySingle("SELECT COUNT(*) FROM logs WHERE source_id='b'"), 'The second spill left b\'s record in memory.');
            self::assertSame((int) $tier->querySingle('SELECT COUNT(*) FROM logs'), (int) $tier->querySingle('SELECT COUNT(*) FROM record_checkpoints'), 'A spill leaves a record checkpoint for each record still in memory.');
            self::assertSame(0, (int) $tier->querySingle('SELECT COUNT(*) FROM record_checkpoints WHERE seq NOT IN (SELECT seq FROM logs)'));
            $index = null;
            $restarted = new LogIndex($path, false, 1073741824, 262144);
            self::assertSame(['offset' => 1], $restarted->checkpoint('b'));
        } finally {
            unset($index, $restarted);
            foreach ([$path, $path.'-wal', $path.'-shm'] as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
        }
    }
    public function testAStoreAtItsBudgetWritesInProportionToWhatItTakesIn(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'baander-log-proportion-');
        $index = null;
        try {
            $budget = 8388608;
            $index = new LogIndex($path, false, $budget, 4194304);
            $index->upsertSource(['id' => 'a', 'status' => 'following']);
            $sequence = 0;
            $peak = 0;
            // One minute of the collector: a retention sweep, then a size check every second while
            // records arrive.
            $minute = static function () use ($index, &$sequence, &$peak, $budget): int {
                self::sweepOrFail($index);
                $bytes = 0;
                for ($second = 0; $second < 60; ++$second) {
                    for ($arrival = 0; $arrival < 2; ++$arrival) {
                        ++$sequence;
                        $record = self::requestLine($sequence, '2026-12-13T12:00:00Z');
                        $index->append('a', 'boot', $sequence, $record, ['offset' => $sequence]);
                        $bytes += strlen($record['message']) + strlen($record['raw']);
                    }
                    $index->pruneToSize($budget);
                    $peak = max($peak, $index->storageBytes());
                }

                return $bytes;
            };
            for ($warmUp = 0; $warmUp < 40; ++$warmUp) {
                $minute();
            }
            $retained = self::diskRows($path);
            self::assertLessThan($sequence - 240, $retained, 'The store reached its budget and gave up records.');
            $before = self::writtenBytes();
            $arrived = 0;
            for ($minutes = 0; $minutes < 60; ++$minutes) {
                $arrived += $minute();
            }
            $written = self::writtenBytes() - $before;
            // Records this short cost mostly index pages, so the factor is far above that of a large store.
            self::assertLessThan(100 * $arrived, $written, sprintf('%d bytes written for %d bytes of records.', $written, $arrived));
            self::assertLessThanOrEqual($budget, $peak, 'File, WAL and shared memory stay within the budget.');
            self::assertGreaterThan(intdiv($retained, 2), self::diskRows($path), 'Making room costs a block of history, not the history.');
        } finally {
            unset($index);
            self::removeStore($path);
        }
    }

    public function testAReaderPausesReclamationButNotCollectionWhileTheBudgetHasRoom(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'baander-log-reader-margin-');
        $index = null;
        $reader = null;
        try {
            $budget = 4194304;
            $index = new LogIndex($path, maxStorageBytes: $budget);
            $index->upsertSource(['id' => 'a', 'status' => 'following']);
            $sequence = 0;
            // Short of the margin, so the next size check wants to drop a block.
            while ($index->storageBytes() < $budget - intdiv($budget, 8)) {
                ++$sequence;
                $index->append('a', 'boot', $sequence, self::requestLine($sequence, '2026-12-13T12:00:00Z'));
            }
            $reader = new \SQLite3($path, SQLITE3_OPEN_READONLY);
            $reader->exec('BEGIN');
            $retained = $reader->querySingle('SELECT COUNT(*) FROM logs');
            $accepted = 0;
            $refusal = null;
            for ($attempt = 0; $attempt < 5000 && null === $refusal; ++$attempt) {
                try {
                    ++$sequence;
                    $index->append('a', 'boot', $sequence, self::requestLine($sequence, '2026-12-13T12:00:00Z'));
                    ++$accepted;
                } catch (LogStorageLimitException $exception) {
                    $refusal = $exception;
                }
            }
            self::assertGreaterThan(0, $accepted, 'The records that fit the budget are collected behind the reader.');
            self::assertNotNull($refusal, 'The budget stays a limit while the reader blocks reclamation.');
            self::assertLessThan($budget + intdiv($budget, 16), $index->storageBytes());
            self::assertSame($retained, $reader->querySingle('SELECT COUNT(*) FROM logs'));
            $reader->exec('COMMIT');
            $reader->close();
            $reader = null;
            $index->pruneToSize($budget);
            self::assertLessThanOrEqual($budget, $index->storageBytes());
            $index->append('a', 'boot', $sequence + 1, self::requestLine($sequence + 1, '2026-12-13T12:00:00Z'));
        } finally {
            $reader?->close();
            unset($index);
            self::removeStore($path);
        }
    }

    public function testRoomIsMadeFromTheOldestHistoryWhicheverSourceArrivedFirst(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'baander-log-oldest-');
        $index = null;
        try {
            $index = new LogIndex($path, maxStorageBytes: 16777216);
            $index->upsertSource(['id' => 'recent', 'status' => 'following']);
            $index->upsertSource(['id' => 'old', 'status' => 'following']);
            // A first catch-up reads one source's whole history before the next source's older one.
            foreach (['recent' => '2026-12-13T12:00:00Z', 'old' => '2026-12-10T12:00:00Z'] as $source => $start) {
                for ($sequence = 1; $sequence <= 1500; ++$sequence) {
                    $index->append($source, 'boot', $sequence, self::requestLine($sequence, $start));
                }
            }
            $budget = intdiv($index->storageBytes() * 2, 3);
            self::assertGreaterThan(0, $index->pruneToSize($budget));
            $reader = new \SQLite3($path, SQLITE3_OPEN_READONLY);
            self::assertSame(1500, $reader->querySingle("SELECT COUNT(*) FROM logs WHERE source_id='recent'"));
            self::assertLessThan(1500, $reader->querySingle("SELECT COUNT(*) FROM logs WHERE source_id='old'"));
            $oldest = $reader->querySingle("SELECT MIN(timestamp) FROM logs WHERE source_id='old'");
            $reader->close();
            $sources = array_column($index->sources()['items'], null, 'id');
            self::assertSame($oldest, $sources['old']['retainedFrom']);
            self::assertNull($sources['recent']['retainedFrom']);
        } finally {
            unset($index);
            self::removeStore($path);
        }
    }

    public function testAnIndexWithOneFullTextTableKeepsItsRecordsSearchableAndGivesThemUpInParts(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'baander-log-adopt-');
        $index = null;
        try {
            $index = new LogIndex($path);
            $index->upsertSource(['id' => 'a', 'status' => 'following']);
            for ($sequence = 1; $sequence <= 320; ++$sequence) {
                $index->append('a', 'boot', $sequence, self::requestLine($sequence, '2026-12-13T12:00:00Z'), ['offset' => $sequence]);
            }
            $index = null;
            // The layout before the full-text index was split: one table over every record, kept
            // by triggers.
            $previous = new \SQLite3($path);
            $previous->enableExceptions(true);
            $previous->exec("DROP TABLE logs_fts_1; DROP TABLE blocks; DELETE FROM metadata WHERE name='spilled_through';
                CREATE VIRTUAL TABLE logs_fts USING fts5(message,raw,content=logs,content_rowid=seq,tokenize='trigram case_sensitive 1');
                CREATE TRIGGER logs_insert AFTER INSERT ON logs BEGIN INSERT INTO logs_fts(rowid,message,raw) VALUES(new.seq,new.message,new.raw); END;
                CREATE TRIGGER logs_delete AFTER DELETE ON logs BEGIN INSERT INTO logs_fts(logs_fts,rowid,message,raw) VALUES('delete',old.seq,old.message,old.raw); END;
                INSERT INTO logs_fts(logs_fts) VALUES('rebuild');");
            $previous->close();
            $index = new LogIndex($path);
            $index->append('a', 'boot', 321, self::requestLine(321, '2026-12-13T12:00:00Z'), ['offset' => 321]);
            self::assertSame(['offset' => 321], $index->checkpoint('a'));
            foreach ([1, 320, 321] as $sequence) {
                self::assertCount(1, $index->query(new LogQuery(search: hash('xxh128', 'track'.$sequence)))['items'], 'Record '.$sequence);
            }
            self::assertCount(321, $index->query(new LogQuery(search: 'GET', limit: 500))['items']);
            $deleted = 0;
            for ($budget = $index->storageBytes(); 0 === $deleted; $budget = intdiv($budget * 9, 10)) {
                $deleted = $index->pruneToSize($budget);
            }
            self::assertLessThanOrEqual(80, $deleted);
            self::assertSame(0, $deleted % 20, 'The earlier records leave a sixteenth at a time.');
            self::assertCount(0, $index->query(new LogQuery(search: hash('xxh128', 'track1')))['items']);
            self::assertCount(1, $index->query(new LogQuery(search: hash('xxh128', 'track320')))['items']);
        } finally {
            unset($index);
            self::removeStore($path);
        }
    }

    public function testASearchForACommonWordWritesNoTemporaryFile(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'baander-log-common-');
        $index = null;
        try {
            $index = new LogIndex($path);
            $index->upsertSource(['id' => 'a', 'status' => 'following']);
            // More matching text than SQLite's sorter holds in memory.
            for ($sequence = 1; $sequence <= 1500; ++$sequence) {
                $record = self::requestLine($sequence, '2026-12-13T12:00:00Z');
                $record['extra'] = ['padding' => str_repeat('p', 4096)];
                $index->append('a', 'boot', $sequence, $record);
            }
            $before = self::writtenBytes();
            $page = $index->query(new LogQuery(search: 'request', limit: 50));
            self::assertLessThan(65536, self::writtenBytes() - $before);
            self::assertCount(50, $page['items']);
            self::assertNotNull($page['nextCursor']);
        } finally {
            unset($index);
            self::removeStore($path);
        }
    }

    public function testAWalkBegunAfterARestartExcludesRecordsThatArriveAndSpillLater(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'baander-log-tier-restart-walk-');
        $index = null;
        try {
            $index = new LogIndex($path, false, 1073741824, 1);
            $index->upsertSource(['id' => 'a', 'status' => 'following']);
            foreach (range(1, 6) as $sequence) {
                self::appendSpillable($index, $sequence, 'before the restart', '2026-12-13T12:00:0'.$sequence.'Z');
            }
            $index->compact();
            self::assertSame(6, self::diskRows($path));
            $index = null;
            $index = new LogIndex($path, false, 1073741824, 1);
            $page = $index->query(new LogQuery(limit: 4));
            self::assertCount(4, $page['items']);
            // Older than the walk's position, so only the snapshot keeps it out.
            self::appendSpillable($index, 7, 'after the snapshot', '2026-12-13T12:00:00Z');
            $index->compact();
            self::assertSame(7, self::diskRows($path));
            $rest = $index->query(new LogQuery(limit: 4, cursor: $page['nextCursor']));
            self::assertSame(['before the restart', 'before the restart'], array_column($rest['items'], 'message'));
        } finally {
            unset($index);
            self::removeStore($path);
        }
    }

    public function testASourceIsForgottenOnceItsRecordsAndItsLastAttemptHaveExpired(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'baander-log-forget-');
        $index = null;
        $restarted = null;
        try {
            $index = new LogIndex($path, false, 1073741824, 262144);
            foreach (['expired' => '2026-11-01', 'attempted' => '2026-12-10', 'retained' => '2026-11-01'] as $id => $day) {
                $index->upsertSource(['id' => $id, 'status' => 'following', 'lastAttemptAt' => $day.'T00:00:00+00:00']);
            }
            $index->append('expired', 'boot', 1, (new LogNormalizer())->normalize('expired', ['timestamp' => '2026-11-01T00:00:00Z']), ['offset' => 1]);
            $index->append('retained', 'boot', 1, (new LogNormalizer())->normalize('retained', ['timestamp' => '2026-12-05T00:00:00Z']), ['offset' => 1]);
            $all = ['expired', 'attempted', 'retained'];
            $index->forgetSources($all, '2026-12-01T00:00:00Z');
            self::assertCount(3, $index->sourceItems(), 'A source stays while a record of it is retained.');
            $index->prune('2026-12-01T00:00:00Z');
            $index->forgetSources($all, '2026-12-01T00:00:00Z');
            self::assertSame(['attempted', 'retained'], array_column($index->sourceItems(), 'id'));
            self::assertNull($index->checkpoint('expired'));
            $index = null;
            $restarted = new LogIndex($path, false, 1073741824, 262144);
            self::assertSame(['attempted', 'retained'], array_column($restarted->sourceItems(), 'id'));
        } finally {
            unset($index, $restarted);
            self::removeStore($path);
        }
    }

    private static function removeStore(string $path): void
    {
        foreach ([$path, $path.'-wal', $path.'-shm'] as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
    }

    /** The bytes this process has passed to write system calls, on whatever file system the store lies. */
    private static function writtenBytes(): int
    {
        preg_match('/^wchar: (\d+)$/m', (string) file_get_contents('/proc/self/io'), $match);

        return (int) $match[1];
    }

    /** One retention sweep in which no step may refuse. */
    private static function sweepOrFail(LogIndex $index): void
    {
        $index->prune('2026-12-01T00:00:00Z');
        $index->compact();
    }

    /**
     * Appends a record padded to pages of its own, past the tier's budget: with a one-byte budget,
     * the next compact spills it with every other record the tier holds.
     * @param array<string, mixed>|null $checkpoint
     */
    private static function appendSpillable(LogIndex $index, int $sequence, string $message, string $timestamp, ?array $checkpoint = null): string
    {
        $record = (new LogNormalizer())->normalize($message, ['timestamp' => $timestamp]);
        $record['extra'] = ['padding' => str_repeat('p', 4096)];
        $id = '';
        $index->pastMemoryBudget(static function () use ($index, $sequence, $record, $checkpoint, &$id): void {
            $id = $index->append('a', 'boot', $sequence, $record, $checkpoint);
        });

        return $id;
    }

    private static function diskRows(string $path): int
    {
        $reader = new \SQLite3($path, SQLITE3_OPEN_READONLY);
        try {
            return (int) $reader->querySingle('SELECT COUNT(*) FROM logs');
        } finally {
            $reader->close();
        }
    }

    /** One retention sweep as the collector runs it: each step runs whether or not an earlier one refused. */
    private static function sweep(LogIndex $index): void
    {
        $steps = [
            static fn (): int => $index->prune('2026-12-01T00:00:00Z'),
            $index->compact(...),
            static fn (): int => $index->pruneToSize($index->maxStorageBytes()),
        ];
        foreach ($steps as $step) {
            try {
                $step();
            } catch (LogStorageLimitException) {
            }
        }
    }
    /** Appends distinct records until the in-memory tier refuses one, and returns how many it accepted. */
    private static function fillTier(LogIndex $index, int &$sequence, string $day): int
    {
        for ($accepted = 0; $accepted < 10000; ++$accepted) {
            $next = $sequence + 1;
            try {
                $index->append('a', 'boot', $next, self::requestLine($next, $day.'T12:00:00Z'), ['offset' => $next]);
            } catch (LogStorageLimitException) {
                return $accepted;
            }
            $sequence = $next;
        }
        self::fail('The in-memory tier never reached its budget.');
    }

    /**
     * Hashed text gives every record its own trigrams, so most of the tier is full-text postings,
     * which a delete only tombstones.
     * @return array<string, mixed>
     */
    private static function requestLine(int $sequence, string $start): array
    {
        $text = sprintf('GET /api/library/tracks/%s 200 "https://baander.app/%s" request_id=%s', hash('xxh128', 'track'.$sequence), hash('xxh3', 'referer'.$sequence), hash('xxh128', 'request'.$sequence));
        $timestamp = (new \DateTimeImmutable($start))->modify('+'.$sequence.' seconds')->format('Y-m-d\TH:i:s\Z');

        return (new LogNormalizer())->normalize($text, ['timestamp' => $timestamp]);
    }

    /** A restart resumes the source at its durable checkpoint, so every record up to that offset must be on the disk store. */
    private static function assertSpilledThroughCheckpoint(string $path, string $source): void
    {
        $restarted = new LogIndex($path, false, 1073741824, 262144);
        $offset = $restarted->checkpoint($source)['offset'] ?? 0;
        self::assertGreaterThan(0, $offset, 'Source '.$source.' spilled records and their checkpoint.');
        $reader = new \SQLite3($path, SQLITE3_OPEN_READONLY);
        try {
            $statement = $reader->prepare('SELECT COUNT(DISTINCT source_sequence) FROM logs WHERE source_id=:source AND source_sequence <= :offset');
            $statement->bindValue(':source', $source, SQLITE3_TEXT);
            $statement->bindValue(':offset', $offset, SQLITE3_INTEGER);
            $spilled = (int) $statement->execute()->fetchArray(SQLITE3_NUM)[0];
        } finally {
            $reader->close();
        }
        self::assertSame($offset, $spilled, 'Source '.$source.' checkpoint '.$offset.' passes records that never reached disk.');
    }
}
