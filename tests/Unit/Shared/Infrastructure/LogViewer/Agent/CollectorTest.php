<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Infrastructure\LogViewer\Agent;

use App\Shared\Application\LogViewer\LogQuery;
use App\Shared\Infrastructure\LogViewer\Agent\AgentConfiguration;
use App\Shared\Infrastructure\LogViewer\Agent\Collector;
use App\Shared\Infrastructure\LogViewer\LogIndex;
use App\Shared\Infrastructure\LogViewer\LogNormalizer;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Helper\Helper;

final class CollectorTest extends TestCase
{
    private string $directory;
    private string $root;
    private LogIndex $index;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/baander-collector-'.(random_bytes(8) |> bin2hex(...));
        $this->root = $this->directory.'/logs';
        mkdir($this->root, 0700, true);
        $this->index = new LogIndex($this->directory.'/logs.sqlite');
    }

    protected function tearDown(): void
    {
        unset($this->index);
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->directory, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $item) {
            $item->isDir() && !$item->isLink() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($this->directory);
    }

    public function testAFileReadToItsEndIsNotOpenedAgainUntilItChanges(): void
    {
        $collector = $this->collector();
        $files = 40;
        for ($boot = 1; $boot <= $files; ++$boot) {
            mkdir($this->root.'/boot-'.$boot);
            $this->write('boot-'.$boot.'/prod.log', 40, 60);
        }
        $collector->tick();
        // The last record of a file has no successor, so it waits for the grace of a second.
        usleep(1100000);
        $collector->tick();
        self::assertCount($files, $this->index->query(new LogQuery(search: 'line 40 ', limit: 100))['items']);
        $reads = self::readCalls();
        for ($cycle = 0; $cycle < 5; ++$cycle) {
            $collector->tick();
        }
        self::assertLessThan($files, self::readCalls() - $reads, 'Five quiet cycles issue fewer reads than there are files.');
        file_put_contents($this->root.'/boot-7/prod.log', self::line(41)."\n".self::line(42)."\n", FILE_APPEND);
        $collector->tick();
        self::assertCount(1, $this->index->query(new LogQuery(search: 'line 41 '))['items']);
    }

    public function testAQuietFileIsLookedAtOnTheSlowCadenceAndReadOnceItGrows(): void
    {
        $this->write('prod.log', 2, 86400);
        $collector = $this->collector(quietLookSeconds: 1.0);
        $collector->tick();
        usleep(1100000);
        $collector->tick();
        file_put_contents($this->root.'/prod.log', self::line(3)."\n".self::line(4)."\n", FILE_APPEND);
        $collector->tick();
        self::assertCount(0, $this->index->query(new LogQuery(search: 'line 3 '))['items'], 'The file is not due yet.');
        usleep(1100000);
        $collector->tick();
        self::assertCount(1, $this->index->query(new LogQuery(search: 'line 3 '))['items']);
    }

    public function testFilesAddedToAWatchedDirectoryWithinOneSecondAreAllFound(): void
    {
        mkdir($this->root.'/boot');
        $collector = $this->collector();
        $collector->tick();
        for ($file = 1; $file <= 5; ++$file) {
            $this->write('boot/worker-'.$file.'.log', 2);
            $collector->tick();
            self::assertCount($file, $this->index->sourceItems());
        }
    }

    public function testANameReplacedByALinkIsNotRead(): void
    {
        $this->write('prod.log', 2);
        $collector = $this->collector();
        $collector->tick();
        file_put_contents($this->directory.'/outside', self::line(7)."\n".self::line(8)."\n");
        unlink($this->root.'/prod.log');
        symlink($this->directory.'/outside', $this->root.'/prod.log');
        $collector->tick();
        $collector->tick();
        self::assertCount(0, $this->index->query(new LogQuery(search: 'line 7 '))['items']);
        self::assertFalse($this->index->sourceItems()[0]['available']);
    }

    public function testASourceIsForgottenOnceItsFileIsGoneAndItsRecordsHaveExpired(): void
    {
        $stale = gmdate('Y-m-d\TH:i:s\Z', time() - 40 * 86400);
        foreach (['kept', 'removed'] as $name) {
            file_put_contents($this->root.'/'.$name.'.log', "[$stale] app.INFO: first\n[$stale] app.INFO: second\n");
        }
        $this->collector()->tick();
        // As the rows of an agent that last looked 40 days ago.
        foreach ($this->index->sourceItems() as $source) {
            $this->index->upsertSource(['id' => $source['id'], 'lastAttemptAt' => $stale]);
        }
        unlink($this->root.'/removed.log');
        $this->collector()->tick();
        self::assertSame(['local:file:'.$this->root.'/kept.log'], array_column($this->index->sourceItems(), 'name'), 'A file that exists keeps its checkpoint, however old its records are.');
    }

    public function testATierThatFillsBetweenTwoRetentionSweepsMakesRoomBeforeItRefuses(): void
    {
        $this->index = new LogIndex($this->directory.'/tier.sqlite', memoryRetentionBytes: 4194304);
        $this->index->upsertSource(['id' => 'busy', 'status' => 'following']);
        $collector = $this->collector(sweepSeconds: 3600.0);
        // Nearly twice the budget arrives before the next sweep is due; a refused record throws.
        for ($sequence = 1; $sequence <= 12000; ++$sequence) {
            $this->index->append('busy', 'boot', $sequence, new LogNormalizer()->normalize(self::line($sequence), []));
            if (0 === $sequence % 100) {
                $collector->tick();
            }
        }
        $reader = new \SQLite3($this->directory.'/tier.sqlite', SQLITE3_OPEN_READONLY);
        self::assertGreaterThan(5000, (int) $reader->querySingle('SELECT COUNT(*) FROM logs'));
        $reader->close();
    }

    public function testARootThatCannotBeListedLeavesTheOnesBeforeItCollected(): void
    {
        $this->write('prod.log', 3);
        mkdir($this->directory.'/other/sealed', 0700, true);
        chmod($this->directory.'/other/sealed', 0);
        if (is_readable($this->directory.'/other/sealed')) {
            self::markTestSkipped('Root lists every directory.');
        }
        $configuration = new AgentConfiguration(['nodeId' => 'local', 'databasePath' => 'unused', 'tokenFile' => 'unused', 'checkpointTokenFile' => 'unused', 'fileRoots' => [['path' => $this->root, 'service' => 'web'], ['path' => $this->directory.'/other', 'service' => 'control']]]);
        try {
            new Collector($configuration, $this->index)->tick();
            self::fail('The cycle reports the directory it cannot list.');
        } catch (\UnexpectedValueException) {
            self::assertSame(2, $this->stored());
        } finally {
            chmod($this->directory.'/other/sealed', 0700);
        }
    }

    public function testAnUnavailableRootForgetsNoSource(): void
    {
        $this->write('prod.log', 2);
        $this->collector()->tick();
        $source = $this->index->sourceItems()[0]['id'];
        $this->index->upsertSource(['id' => $source, 'lastAttemptAt' => '2020-01-01T00:00:00+00:00']);
        $this->index->prune(gmdate('c', time() + 86400));
        rename($this->root, $this->directory.'/unmounted');
        $collector = $this->collector();
        $collector->tick();
        self::assertContains($source, array_column($this->index->sourceItems(), 'id'));
        rename($this->directory.'/unmounted', $this->root);
    }

    public function testHistoryTheStoreCannotKeepIsSkippedBeforeItIsRead(): void
    {
        $this->index = new LogIndex($this->directory.'/logs.sqlite', maxStorageBytes: 1048576);
        $records = $this->history('prod.log', 1200, 7200, 60);
        $this->collector()->tick();
        $read = $this->stored();
        self::assertEqualsWithDelta(262, $read, 2, 'A store of 1 MiB holds the records of at most 256 KiB of a file.');
        self::assertSame(1200, $this->skippedRecords('prod.log') + $read + 1, 'Only the last record waits, for the grace of a second.');
        self::assertSame($records[1198], $this->newest(1)[0]);
        self::assertSame([], array_diff($this->newest(500), $records), 'Reading starts at a record, never inside one.');
        $source = $this->source('prod.log');
        self::assertSame('gap', $source['status']);
        self::assertSame(['Unread history exceeded log storage; skipped its oldest '.Helper::formatMemory(1000 * $this->skippedRecords('prod.log')).'.'], $source['issues']);

        $this->index = new LogIndex($this->directory.'/logs.sqlite', maxStorageBytes: 1048576);
        $added = $this->history('prod.log', 3, 50, 10);
        $this->collector()->tick();
        self::assertSame($read + 3, $this->stored(), 'A restarted agent reads on where the last one stopped.');
        self::assertSame([$added[1], $added[0], $records[1199]], $this->newest(3));
        self::assertSame($source['issues'], $this->source('prod.log')['issues']);
    }

    public function testASourceNamesAllItsSkippedHistoryInOneIssue(): void
    {
        $this->index = new LogIndex($this->directory.'/logs.sqlite', maxStorageBytes: 1048576);
        $collector = $this->collector();
        $this->history('prod.log', 1200, 7200, 3600);
        $collector->tick();
        $skipped = $this->skippedRecords('prod.log');
        $this->history('prod.log', 1200, 3500, 60);
        $collector->tick();
        self::assertSame(2400, $this->skippedRecords('prod.log') + $this->stored() + 1);
        self::assertGreaterThan($skipped + 900, $this->skippedRecords('prod.log'));
        self::assertSame(['Unread history exceeded log storage; skipped its oldest '.Helper::formatMemory(1000 * $this->skippedRecords('prod.log')).'.'], $this->source('prod.log')['issues']);
    }

    public function testAnAgentKilledBeforeItsFirstSpillNamesTheSkippedHistoryOnce(): void
    {
        $this->history('prod.log', 2000, 7200, 60);
        $issues = [];
        for ($start = 0; $start < 2; ++$start) {
            $this->index = new LogIndex($this->directory.'/logs.sqlite', maxStorageBytes: 1048576, memoryRetentionBytes: 4194304);
            self::assertNull($this->index->checkpoint(LogIndex::sourceId('local:file:'.$this->root.'/prod.log')));
            $this->collector()->tick(pause: static fn (): bool => true);
            $issues[] = $this->source('prod.log')['issues'];
        }
        self::assertSame(['Unread history exceeded log storage; skipped its oldest 673 KiB.'], $issues[0]);
        self::assertSame($issues[0], $issues[1]);
    }

    public function testARefusalDuringTheCatchUpLeavesOnlyTheSkippedHistoryAsAnIssue(): void
    {
        $this->index = new LogIndex($this->directory.'/logs.sqlite', maxStorageBytes: 1048576, memoryRetentionBytes: 1048576);
        $this->history('prod.log', 1000, 7200, 60);
        $collector = $this->collector();
        $collector->tick();
        $skipped = 'Unread history exceeded log storage; skipped its oldest 464 KiB.';
        self::assertSame([$skipped, 'Log storage limit reached; ingestion is suspended until the in-memory tier spills.'], $this->source('prod.log')['issues']);
        for ($cycle = 0; $cycle < 50 && [] === $this->newest(1, 'record 998 of'); ++$cycle) {
            $this->index->compact();
            $collector->tick();
        }
        self::assertCount(1, $this->newest(1, 'record 998 of'));
        self::assertSame([$skipped], $this->source('prod.log')['issues']);
    }

    public function testTheNewestRecordsAreKeptWhicheverFileTheyAreIn(): void
    {
        $this->index = new LogIndex($this->directory.'/logs.sqlite', maxStorageBytes: 1048576);
        $yesterday = $this->history('yesterday.log', 200, 90000, 86400);
        // The last record of the quiet file is older than that of the busy one, whose last hour alone exceeds the store.
        $this->history('quiet.log', 60, 3600, 20);
        $this->history('busy.log', 1200, 3600, 1);
        $this->collector()->tick();
        // The store holds the last 12 minutes of both.
        self::assertEqualsWithDelta(48, $this->skippedRecords('quiet.log'), 3);
        self::assertEqualsWithDelta(950, $this->skippedRecords('busy.log'), 10);
        self::assertSame(199, $this->skippedRecords('yesterday.log'));

        $read = $this->stored();
        $added = $this->history('yesterday.log', 2, 5, 1);
        // A larger store, so that retention takes none of the records compared below.
        $this->index = new LogIndex($this->directory.'/logs.sqlite');
        $this->collector()->tick();
        self::assertSame($read + 2, $this->stored());
        self::assertSame([$added[0], $yesterday[199]], $this->newest(2, 'of yesterday'), 'A skipped file is collected from its last record on.');
    }

    public function testOnlyARegularCycleSkipsAndOnlyWhatExceedsTheStore(): void
    {
        $this->index = new LogIndex($this->directory.'/logs.sqlite', maxStorageBytes: 1048576);
        $this->history('old.log', 100, 7200, 3600);
        $this->history('new.log', 130, 7200, 60);
        $collector = $this->collector();
        $collector->tick();
        self::assertSame(228, $this->stored());
        self::assertSame(['following', 'following'], array_column($this->index->sourceItems(), 'status'));
        $this->history('old.log', 400, 50, 1);
        $collector->tick('abcdef123456');
        self::assertSame(630, $this->stored(), 'A final collection reads the whole of what is unread.');
        $this->history('new.log', 400, 50, 1);
        $collector->tick();
        self::assertSame(1030, $this->stored() + $this->skippedRecords('new.log') + 1);
        self::assertGreaterThan(100, $this->skippedRecords('new.log'));
    }

    public function testAnArchiveOlderThanWhatTheStoreHoldsIsSkippedWhole(): void
    {
        $this->index = new LogIndex($this->directory.'/logs.sqlite', maxStorageBytes: 1048576);
        $this->history('live.log', 200, 3600, 1800);
        $contents = [];
        foreach (['recent.log' => 1200, 'old.log' => 7200, 'old-a.log' => 7200, 'old-b.log' => 7200] as $name => $age) {
            $this->history($name, 200, $age + 600, $age);
            $contents[$name] = (string) file_get_contents($this->root.'/'.$name);
            unlink($this->root.'/'.$name);
        }
        foreach (['recent.log' => 1200, 'old.log' => 7200] as $name => $age) {
            file_put_contents($this->root.'/'.$name.'.gz', gzencode($contents[$name]));
            touch($this->root.'/'.$name.'.gz', time() - $age);
        }
        $zip = new \ZipArchive();
        $zip->open($this->root.'/old.zip', \ZipArchive::CREATE);
        $zip->addFromString('old-a.log', $contents['old-a.log']);
        $zip->addFromString('old-b.log', $contents['old-b.log'].$contents['old-b.log']);
        $zip->close();
        touch($this->root.'/old.zip', time() - 7200);
        $this->collector()->tick();
        self::assertSame('following', $this->source('live.log')['status'], 'An archive written later takes no room from a file.');
        self::assertSame('archived', $this->source('recent.log.gz', 'recent.log')['status']);
        foreach ([['old.log.gz', 'old.log', '195 KiB'], ['old.zip', 'old-a.log', '195 KiB'], ['old.zip', 'old-b.log', '390 KiB']] as [$archive, $member, $amount]) {
            $skipped = $this->source($archive, $member);
            self::assertSame('gap', $skipped['status']);
            self::assertSame(['Unread history exceeded log storage; skipped its oldest '.$amount.'.'], $skipped['issues']);
        }
        $read = $this->stored();
        self::assertCount(0, $this->newest(1, 'of old'));
        $this->collector()->tick();
        self::assertSame($read, $this->stored(), 'A restarted agent does not read the skipped archive.');
    }

    /**
     * Appends two-line records of 1,000 bytes, spread evenly between two ages in seconds.
     * @return list<string>
     */
    private function history(string $name, int $records, int $from, int $to): array
    {
        $written = [];
        for ($record = 0; $record < $records; ++$record) {
            $at = time() - $from + ($from - $to) * $record / $records;
            $line = sprintf("[%s.%06d+00:00] app.DEBUG: record %d of %s\n  ", gmdate('Y-m-d\TH:i:s', (int) $at), ($at - (int) $at) * 1000000, $record, $name);
            $written[] = substr($line.(random_bytes(500) |> bin2hex(...)), 0, 999)."\n";
        }
        file_put_contents($this->root.'/'.$name, $written, FILE_APPEND);
        touch($this->root.'/'.$name, time() - $to);

        return $written;
    }

    /** @return array<string, mixed> */
    private function source(string $file, ?string $member = null): array
    {
        return array_column($this->index->sourceItems(), null, 'id')[LogIndex::sourceId('local:file:'.$this->root.'/'.$file.(null === $member ? '' : ':member:'.$member))];
    }

    private function skippedRecords(string $file): int
    {
        return intdiv($this->index->checkpoint($this->source($file)['id'])['skippedBytes'] ?? 0, 1000);
    }

    /** @return list<string> the newest retained records first */
    private function newest(int $records, string $search = ''): array
    {
        return array_column($this->index->query(new LogQuery(search: $search, limit: $records))['items'], 'raw');
    }

    /** How many records the index ever stored, the pruned ones included. */
    private function stored(): int
    {
        $reader = new \SQLite3($this->directory.'/logs.sqlite', SQLITE3_OPEN_READONLY);

        return (int) $reader->querySingle("SELECT seq FROM sqlite_sequence WHERE name='logs'");
    }

    private function collector(float $quietLookSeconds = 10.0, float $sweepSeconds = 0.0): Collector
    {
        return new Collector(new AgentConfiguration(['nodeId' => 'local', 'databasePath' => $this->directory.'/logs.sqlite', 'tokenFile' => $this->directory.'/token', 'checkpointTokenFile' => $this->directory.'/checkpoint-token', 'fileRoots' => [['path' => $this->root, 'service' => 'web']]]), $this->index, sweepSeconds: $sweepSeconds, quietLookSeconds: $quietLookSeconds);
    }

    private function write(string $name, int $lines, int $age = 0): void
    {
        $text = '';
        for ($line = 1; $line <= $lines; ++$line) {
            $text .= self::line($line)."\n";
        }
        file_put_contents($this->root.'/'.$name, $text);
        touch($this->root.'/'.$name, time() - $age);
    }

    private static function line(int $number): string
    {
        return sprintf('%s line %d of the log', gmdate('Y-m-d\TH:i:s\Z'), $number);
    }

    /** The read system calls this process has made; an opened file takes at least one. */
    private static function readCalls(): int
    {
        preg_match('/^syscr: (\d+)$/m', (string) file_get_contents('/proc/self/io'), $match);

        return (int) $match[1];
    }
}
