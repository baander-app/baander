<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Shared\Application\LogViewer\LogQuery;
use App\Shared\Infrastructure\LogViewer\Agent\AgentConfiguration;
use App\Shared\Infrastructure\LogViewer\Agent\AgentProtocol;
use App\Shared\Infrastructure\LogViewer\Agent\CheckpointExchange;
use App\Shared\Infrastructure\LogViewer\Agent\CollectionLoop;
use App\Shared\Infrastructure\LogViewer\Agent\Collector;
use App\Shared\Infrastructure\LogViewer\Agent\DockerClient;
use App\Shared\Infrastructure\LogViewer\Agent\DockerLogSession;
use App\Shared\Infrastructure\LogViewer\ArchiveReader;
use App\Shared\Infrastructure\LogViewer\LogIndex;
use App\Shared\Infrastructure\LogViewer\LogNormalizer;
use App\Shared\Infrastructure\LogViewer\LogStorageLimitException;
use Baander\Containers\Docker\Target;
use Baander\Core\EnvironmentVariable;
use Baander\Core\PhpRole;
use Baander\Deployment\Observability\LogCollection;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

final class LogAgentTest extends TestCase
{
    private const string FILE_GENERATION_CHANGED = 'File generation changed; history before the observed boundary may be unavailable.';

    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/baander-log-agent-'.(random_bytes(8) |> bin2hex(...));
        mkdir($this->directory, 0700);
        mkdir($this->directory.'/logs', 0700);
        file_put_contents($this->directory.'/token', str_repeat('a', 40));
        file_put_contents($this->directory.'/checkpoint-token', str_repeat('b', 40));
    }

    protected function tearDown(): void
    {
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->directory, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $item) {
            $item->isDir() && !$item->isLink() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($this->directory);
    }

    private function config(): AgentConfiguration
    {
        return new AgentConfiguration(['nodeId' => 'local', 'databasePath' => $this->directory.'/logs.sqlite', 'tokenFile' => $this->directory.'/token', 'checkpointTokenFile' => $this->directory.'/checkpoint-token', 'fileRoots' => [['path' => $this->directory.'/logs', 'service' => 'web']]]);
    }

    public function testFilesArchivesAndRestartUseDurableCheckpointsWithAuthenticatedReads(): void
    {
        $now = time();
        $firstTime = gmdate('c', $now - 2);
        $secondTime = gmdate('c', $now - 1);
        file_put_contents($this->directory.'/logs/app.log', "[$firstTime] app.INFO: first\n[$secondTime] app.ERROR: second\n");
        file_put_contents($this->directory.'/logs/old.log.gz', gzencode("[$firstTime] app.INFO: archived\n"));
        $index = new LogIndex($this->directory.'/logs.sqlite');
        $collector = new Collector($this->config(), $index);
        // A final pass flushes a stopped producer's last logical record.
        $collector->tick('abcdef123456');
        $first = $index->query(new LogQuery());
        self::assertCount(3, $first['items']);
        new Collector($this->config(), $index)->tick('abcdef123456');
        self::assertCount(3, $index->query(new LogQuery())['items']);
        foreach ($first['items'] as $record) {
            self::assertMatchesRegularExpression('/\A[0-9a-f]{32}\z/', $record['id']);
            self::assertSame($record['raw'], $index->detail($record['id'])['raw'], 'The restarted collector keeps each record under its digest.');
        }
        $archived = array_find($first['items'], static fn (array $record): bool => str_contains($record['raw'], 'archived'));
        self::assertIsArray($archived);
        self::assertSame(hash_file('xxh128', $this->directory.'/logs/old.log.gz'), $index->checkpoint($archived['sourceId'])['generation'] ?? null);
        $protocol = new AgentProtocol($this->config(), new LogIndex($this->directory.'/logs.sqlite', true));
        self::assertSame(401, $protocol->handle('GET', '/entries', [], 'Bearer incorrect')[0]);
        self::assertSame(200, $protocol->handle('GET', '/entries', [], 'Bearer '.str_repeat('a', 40))[0]);
        self::assertSame(422, $protocol->handle('GET', '/entries', ['sources' => 'unadmitted'], 'Bearer '.str_repeat('a', 40))[0]);
        self::assertSame(404, $protocol->handle('GET', '/sql', [], 'Bearer '.str_repeat('a', 40))[0]);
        self::assertSame(422, $protocol->handle('GET', '/entries', ['path' => '/etc/passwd'], 'Bearer '.str_repeat('a', 40))[0]);
    }

    public function testSymlinkOutsideRootIsNeverCollectedAndMissingRootsReportGap(): void
    {
        file_put_contents($this->directory.'/secret.log', "secret\n");
        symlink($this->directory.'/secret.log', $this->directory.'/logs/link.log');
        $index = new LogIndex($this->directory.'/logs.sqlite');
        new Collector($this->config(), $index)->tick('abcdef123456');
        self::assertSame([], $index->query(new LogQuery())['items']);
        unlink($this->directory.'/logs/link.log');
        rmdir($this->directory.'/logs');
        new Collector($this->config(), $index)->tick();
        self::assertSame('gap', $index->sources()['items'][0]['status']);
    }
    private static function fillTheInMemoryTier(LogIndex $index): void
    {
        $index->upsertSource(['id' => 'filler', 'status' => 'following']);
        $refused = false;
        for ($sequence = 1; $sequence <= 50000 && !$refused; ++$sequence) {
            $text = sprintf('GET /api/library/tracks/%s 200 request_id=%s', hash('xxh128', 'track'.$sequence), hash('xxh128', 'request'.$sequence));
            try {
                $index->append('filler', 'boot', $sequence, (new LogNormalizer())->normalize($text, ['timestamp' => gmdate('c')]));
            } catch (LogStorageLimitException) {
                $refused = true;
            }
        }
        self::assertTrue($refused, 'The in-memory tier reached its budget.');
    }

    /** @return array<string, array<string, mixed>> the collected sources whose origin is the path, by kind and name */
    private static function sourcesFrom(LogIndex $index, string $path): array
    {
        $sources = [];
        foreach ($index->sources()['items'] as $source) {
            if (($source['originPath'] ?? null) === $path) {
                $sources[$source['kind'].':'.$source['name']] = $source;
            }
        }
        ksort($sources);

        return $sources;
    }

    public function testAFinalCollectionDrainsARetiringServiceWhileTheInMemoryTierIsFull(): void
    {
        $index = new LogIndex($this->directory.'/logs.sqlite', memoryRetentionBytes: 262144);
        self::fillTheInMemoryTier($index);
        $now = gmdate('c');
        file_put_contents($this->directory.'/logs/app.log', "[$now] app.INFO: retiring worker drained\n");
        new Collector($this->config(), $index)->tick('abcdef123456');
        self::assertCount(1, $index->query(new LogQuery(search: 'retiring worker drained'))['items']);
    }

    /** Writes records straight to the disk store, so the agent opens an index this full. */
    private static function seedDiskStore(string $path, int $records, \Closure $text): void
    {
        $seed = new LogIndex($path, maxStorageBytes: 16777216);
        for ($sequence = 1; $sequence <= $records; ++$sequence) {
            $record = new LogNormalizer()->normalize($text($sequence), ['timestamp' => gmdate('c')]);
            $seed->append('seed', 'boot', $sequence, $record);
        }
    }

    /** One reclamation pass drops at most four of this store's twenty blocks, so it fails the agent's first prunes against a 1 MiB budget. */
    private static function seedDiskStoreFarOverItsBudget(string $path): void
    {
        self::seedDiskStore($path, 1200, static fn (int $sequence): string => str_repeat(sprintf('entry-%04d ', $sequence), 200));
    }

    public function testAStoreSomewhatOverItsBudgetRecoversWithinAFewCyclesAndKeepsMostOfItsRecords(): void
    {
        $path = $this->directory.'/logs.sqlite';
        // Every record carries hundreds of distinct trigrams, so the full-text index outweighs the
        // rows.
        self::seedDiskStore($path, 4000, static fn (int $sequence): string => sprintf(
            '%s %s %s %s',
            hash('xxh128', $sequence.':1'),
            hash('xxh128', $sequence.':2'),
            hash('xxh128', $sequence.':3'),
            hash('xxh128', $sequence.':4'),
        ));
        $opened = new LogIndex($path);
        $budget = intdiv($opened->storageBytes() * 16, 17) + 4096;
        unset($opened);
        $index = new LogIndex($path, maxStorageBytes: $budget);
        $collector = new Collector($this->config(), $index);
        for ($cycle = 1; $cycle <= 3 && $index->storageBytes() > $budget; ++$cycle) {
            try {
                $collector->tick();
            } catch (LogStorageLimitException) {
            }
        }
        self::assertLessThanOrEqual($budget, $index->storageBytes(), 'Three cycles bring the disk store under its budget.');
        $reader = new \SQLite3($path, SQLITE3_OPEN_READONLY);
        $retained = (int) $reader->querySingle('SELECT COUNT(*) FROM logs');
        $reader->close();
        self::assertGreaterThan(intdiv(4000 * 2, 3), $retained, 'A small overshoot costs at most a third of the records.');
    }

    public function testATierFullBehindADiskStoreOverBudgetAdmitsRecordsOnceTheDiskRecovers(): void
    {
        self::seedDiskStoreFarOverItsBudget($this->directory.'/logs.sqlite');
        $index = new LogIndex($this->directory.'/logs.sqlite', maxStorageBytes: 1048576, memoryRetentionBytes: 262144);
        $collector = new Collector($this->config(), $index, sweepSeconds: 0.0);
        self::fillTheInMemoryTier($index);
        $now = time();
        // The second record closes the first, so the first is complete without a grace flush.
        file_put_contents($this->directory.'/logs/app.log', '['.gmdate('c', $now - 1).'] app.INFO: written while the tier was full'."\n".'['.gmdate('c', $now).'] app.INFO: still open'."\n");
        try {
            $collector->tick();
            self::fail('The first sweep cannot bring the disk store under its budget.');
        } catch (LogStorageLimitException $error) {
            self::assertStringContainsString('Log storage limit reached', $error->getMessage());
        }
        $collected = static fn (): int => count($index->query(new LogQuery(search: 'written while the tier was full'))['items']);
        for ($sweep = 0; $sweep < 20 && 0 === $collected(); ++$sweep) {
            try {
                $collector->tick();
            } catch (LogStorageLimitException) {
            }
        }
        self::assertSame(1, $collected(), 'The tier spills and collection resumes once the disk store has room.');
    }

    public function testAFinalCollectionIsReportedCompleteWhileStorageMaintenanceFails(): void
    {
        self::seedDiskStoreFarOverItsBudget($this->directory.'/logs.sqlite');
        $index = new LogIndex($this->directory.'/logs.sqlite', maxStorageBytes: 1048576, memoryRetentionBytes: 262144);
        $collector = new Collector($this->config(), $index);
        file_put_contents($this->directory.'/logs/app.log', '['.gmdate('c')."] app.INFO: retiring worker drained\n");
        $exchange = new CheckpointExchange($this->directory.'/logs.sqlite');
        $request = $exchange->request('abcdef123456', 5.0);
        $exchange->process($collector);
        self::assertSame(['complete' => true, 'containerId' => 'abcdef123456'], $exchange->result($request));
        self::assertCount(1, $index->query(new LogQuery(search: 'retiring worker drained'))['items']);
        try {
            $collector->tick();
            self::fail('The next regular cycle reports the storage maintenance that failed.');
        } catch (LogStorageLimitException $error) {
            self::assertStringContainsString('Log storage limit reached', $error->getMessage());
        }
    }

    public function testAFileRefusedByAFullInMemoryTierCatchesUpAndReportsCurrentOnceASpillMakesRoom(): void
    {
        $path = $this->directory.'/logs/app.log';
        $index = new LogIndex($this->directory.'/logs.sqlite', memoryRetentionBytes: 262144);
        $collector = new Collector($this->config(), $index);
        self::fillTheInMemoryTier($index);
        $now = time();
        // The second record closes the first, so the first is complete without a grace flush.
        file_put_contents($path, '['.gmdate('c', $now - 1).'] app.INFO: written while the tier was full'."\n".'['.gmdate('c', $now).'] app.INFO: still open'."\n");
        $collector->tick();
        self::assertCount(0, $index->query(new LogQuery(search: 'written while the tier was full'))['items']);
        $sources = self::sourcesFrom($index, $path);
        self::assertCount(1, $sources);
        $refused = array_first($sources);
        self::assertSame('catching_up', $refused['status']);
        self::assertTrue($refused['available']);
        self::assertStringContainsString('Log storage limit reached', implode(' ', $refused['issues']));
        $index->compact();
        $collector->tick();
        self::assertCount(1, $index->query(new LogQuery(search: 'written while the tier was full'))['items']);
        $current = array_first(self::sourcesFrom($index, $path));
        self::assertSame('following', $current['status']);
        self::assertSame([], $current['issues']);
    }

    public function testARefusalKeepsAGapTheFileAlreadyReported(): void
    {
        $path = $this->directory.'/logs/collection-gaps.jsonl';
        file_put_contents($path, json_encode(['timestamp' => gmdate('c'), 'message' => 'Final collection failed', 'coverage' => 'gap'])."\n");
        $index = new LogIndex($this->directory.'/logs.sqlite', memoryRetentionBytes: 262144);
        $collector = new Collector($this->config(), $index);
        $collector->tick('abcdef123456');
        self::assertSame('gap', array_first(self::sourcesFrom($index, $path))['status']);
        self::fillTheInMemoryTier($index);
        file_put_contents($path, json_encode(['timestamp' => gmdate('c'), 'message' => 'written while the tier was full'])."\n".json_encode(['timestamp' => gmdate('c'), 'message' => 'still open'])."\n", FILE_APPEND);
        $collector->tick();
        $refused = array_first(self::sourcesFrom($index, $path));
        self::assertSame('gap', $refused['status']);
        self::assertStringContainsString('Log storage limit reached', implode(' ', $refused['issues']));
        $index->compact();
        $collector->tick();
        self::assertCount(1, $index->query(new LogQuery(search: 'written while the tier was full'))['items']);
        $current = array_first(self::sourcesFrom($index, $path));
        self::assertSame('gap', $current['status']);
        self::assertContains('Worker retirement reported an incomplete final collection.', $current['issues']);
    }

    public function testAnArchiveRefusedByAFullInMemoryTierCatchesUpAndReportsArchivedOnceSpillsMakeRoom(): void
    {
        if (!extension_loaded('zip')) {
            self::markTestSkipped('ZIP runtime required.');
        }
        $path = $this->directory.'/logs/rotated.zip';
        $zip = new \ZipArchive();
        $zip->open($path, \ZipArchive::CREATE);
        $zip->addFromString('a.log', "first member record\n");
        // More than the room one spill leaves, so the tier refuses the second member part-way.
        $records = array_map(static fn (int $number): string => sprintf("second member record %04d %s\n", $number, hash('xxh128', 'record'.$number)), range(1, 1000));
        $zip->addFromString('b.log', implode('', $records));
        $zip->close();
        $index = new LogIndex($this->directory.'/logs.sqlite', memoryRetentionBytes: 262144);
        $collector = new Collector($this->config(), $index);
        self::fillTheInMemoryTier($index);
        $index->compact();
        $collector->tick();
        $sources = self::sourcesFrom($index, $path);
        self::assertSame(['archive:rotated.zip:a.log', 'archive:rotated.zip:b.log', 'file:local:file:'.$path], array_keys($sources));
        foreach ($sources as $name => $source) {
            self::assertSame('catching_up', $source['status'], $name);
            self::assertTrue($source['available'], $name);
            self::assertStringContainsString('Log storage limit reached', implode(' ', $source['issues']), $name);
        }
        for ($spill = 0; $spill < 50 && 'archived' !== $sources['archive:rotated.zip:b.log']['status']; ++$spill) {
            $index->compact();
            $collector->tick();
            $sources = self::sourcesFrom($index, $path);
        }
        foreach ($sources as $name => $source) {
            self::assertSame('archived', $source['status'], $name);
            self::assertSame([], $source['issues'], $name);
            self::assertTrue($source['available'], $name);
        }
        foreach (['first member record', 'second member record 0001', 'second member record 1000'] as $line) {
            self::assertCount(1, $index->query(new LogQuery(search: $line))['items'], $line);
        }
    }
    public function testDockerInventoryFramesReplayAndOwnerAdmission(): void
    {
        $socket = $this->directory.'/docker.sock';
        $listener = stream_socket_server('unix://'.$socket, $errno, $error);
        self::assertIsResource($listener);
        $id = str_repeat('a', 64);
        $excluded = str_repeat('c', 64);
        $timestamp = gmdate('Y-m-d\TH:i:s').'.000000000Z';
        $payload = $timestamp." identical\n".$timestamp." identical\n";
        $inventoryFile = $this->directory.'/docker-inventory';
        file_put_contents($inventoryFile, 'present');
        $payloadFile = $this->directory.'/docker-payload';
        file_put_contents($payloadFile, "\x01\0\0\0".pack('N', strlen($payload)).$payload);
        file_put_contents($this->directory.'/docker-events', '');
        $pid = LogAgentStreamingDaemon::spawn($listener, [
            '/v1.45/info' => static fn(): string => json_encode(['ID' => 'expected-daemon']),
            '/v1.45/containers/json' => static fn(): string => 'present' === file_get_contents($inventoryFile) ? json_encode([['Id' => $id], ['Id' => $excluded]]) : '[]',
            '/v1.45/containers/'.$id.'/json' => static fn(): string => json_encode(['Id' => $id, 'Config' => ['Labels' => ['com.docker.compose.project' => 'preview', 'com.docker.compose.service' => 'web'], 'Tty' => false], 'State' => ['StartedAt' => 'boot'], 'HostConfig' => ['LogConfig' => ['Type' => 'json-file']]]),
            '/v1.45/containers/'.$excluded.'/json' => static fn(): string => json_encode(['Id' => $excluded, 'Config' => ['Labels' => ['com.docker.compose.project' => 'other', 'com.docker.compose.service' => 'web']]]),
        ], $payloadFile, $this->directory.'/docker-events', $this->directory.'/docker-requests', $this->directory.'/docker-stop');
        try {
            $config = new AgentConfiguration(array_replace($this->config()->values, ['dockerSocket' => $socket, 'expectedDaemonId' => 'expected-daemon', 'containerGroups' => [['labels' => ['com.docker.compose.project' => 'preview'], 'services' => ['web']]]]));
            $index = new LogIndex($this->directory.'/logs.sqlite');
            $collector = new Collector($config, $index);
            $collector->tick();
            self::assertCount(2, $index->query(new LogQuery())['items']);
            $collector->tick();
            self::assertCount(2, $index->query(new LogQuery())['items'], 'A silent followed stream adds nothing.');
            self::assertTrue($index->query(new LogQuery())['coverage']['complete']);
            $appended = $timestamp." distinct same timestamp\n";
            file_put_contents($payloadFile, "\x01\0\0\0".pack('N', strlen($appended)).$appended, FILE_APPEND);
            usleep(150000);
            $collector->tick();
            self::assertCount(3, $index->query(new LogQuery())['items'], 'A record appended behind the stream arrives through it.');
            $collector->tick();
            self::assertCount(3, $index->query(new LogQuery())['items']);
            self::assertTrue($index->query(new LogQuery())['coverage']['complete']);
            new Collector($config, $index)->tick();
            $records = $index->query(new LogQuery())['items'];
            self::assertCount(6, $records);
            self::assertTrue($records[0]['extra']['collectionReplay']['uncertain']);
            $activeSources = array_column($index->sources()['items'], null, 'id');
            self::assertTrue($activeSources[LogIndex::sourceId('local:container:'.$id)]['available']);
            self::assertFalse($index->query(new LogQuery())['coverage']['complete']);
            self::assertCount(2, $index->sources()['items']);
            $rotatedPayload = $timestamp." distinct same timestamp\n";
            file_put_contents($payloadFile, "\x01\0\0\0".pack('N', strlen($rotatedPayload)).$rotatedPayload);
            new Collector($config, $index)->tick();
            $records = $index->query(new LogQuery())['items'];
            // A reconnect after rotation cannot prove continuity, so the retained boundary line is
            // re-collected as an explicitly marked replay, and the rotation itself is flagged.
            self::assertCount(7, $records);
            self::assertTrue($records[0]['extra']['collectionReplay']['uncertain']);
            $issuesAfterRotation = array_merge(...array_column($index->sources()['items'], 'issues'));
            self::assertStringContainsString('boundary is missing', implode(' ', $issuesAfterRotation));
            $wrongDaemon = new AgentConfiguration(array_replace($config->values, ['expectedDaemonId' => 'other-daemon']));
            new Collector($wrongDaemon, $index)->tick();
            self::assertCount(7, $index->query(new LogQuery())['items']);
            $issuesAfterMismatch = array_merge(...array_column($index->sources()['items'], 'issues'));
            self::assertStringContainsString('identity mismatch', implode(' ', $issuesAfterMismatch));

            $largePayload = '';
            for ($number = 0; $number < 140; ++$number) {
                $line = $timestamp.' backlog-'.$number.' '.str_repeat('x', 131072)."\n";
                $largePayload .= "\x01\0\0\0".pack('N', strlen($line)).$line;
            }
            file_put_contents($payloadFile, $largePayload);
            unset($largePayload);
            $sourceId = LogIndex::sourceId('bounded-backlog-fixture');
            $index->upsertSource(['id' => $sourceId, 'status' => 'catching_up']);
            $session = new DockerLogSession(new DockerClient($socket), '/containers/'.$id.'/logs', false);
            $collected = 0;
            $received = [];
            $consume = static function (array $record) use ($index, $sourceId, &$collected, &$received): void {
                $received[] = strstr($record['raw'], ' ', true);
                $index->append($sourceId, 'backlog', ++$collected, new LogNormalizer()->normalize('backlog-'.$collected), ['sequence' => $collected]);
            };
            self::assertFalse($session->collect($consume, seconds: 10));
            self::assertGreaterThan(0, $index->checkpoint($sourceId)['sequence']);
            self::assertLessThan(140, $collected);
            self::assertTrue($session->collect($consume, seconds: 10));
            self::assertSame(140, $collected);
            self::assertSame(140, $index->checkpoint($sourceId)['sequence']);
            $expectedBacklog = array_map(static fn (int $number): string => 'backlog-'.$number, range(0, 139));
            self::assertSame($expectedBacklog, $received);
            // A stopped container ends its followed stream after the tail, which is what the final
            // collection drains to completeness. Draining the 140 backlog records of 128 KiB through
            // the normalizer and the full-text index is CPU-bound and slows with the host's load, so
            // the deadline only bounds a stalled drain.
            file_put_contents($this->directory.'/docker-stop', '');
            new Collector($config, $index)->tick($id, microtime(true) + 120);
            $containerSource = LogIndex::sourceId('local:container:'.$id);
            self::assertSame(147, $index->checkpoint($containerSource)['sequence']);
            $sources = array_column($index->sources()['items'], null, 'id');
            self::assertTrue($sources[$containerSource]['finalCheckpoint']);

            $firstTime = gmdate('Y-m-d\TH:i:s', time() + 1).'Z';
            $secondTime = gmdate('Y-m-d\TH:i:s', time() + 2).'Z';
            $thirdTime = gmdate('Y-m-d\TH:i:s', time() + 3).'Z';
            $stderr = $firstTime." pending stderr before restart\n";
            $stdout = $secondTime." committed stdout\n".$thirdTime." later stdout\n";
            file_put_contents($payloadFile, "\x02\0\0\0".pack('N', strlen($stderr)).$stderr."\x01\0\0\0".pack('N', strlen($stdout)).$stdout);
            $interleaved = new DockerLogSession(new DockerClient($socket), '/containers/'.$id.'/logs', false);
            try {
                $interleaved->collect(static function (array $record) use ($index, $containerSource, $secondTime): void {
                    self::assertSame('committed stdout', $record['raw']);
                    $index->append($containerSource, 'boot', 147, new LogNormalizer()->normalize($record['raw']), ['timestamp' => $record['checkpointTimestamp'], 'resumeThrough' => $secondTime, 'sequence' => 147, 'boundary' => []]);
                    throw new \RuntimeException('Simulated collector interruption.');
                });
                self::fail('Interruption must stop the session.');
            } catch (\RuntimeException $error) {
                self::assertSame('Simulated collector interruption.', $error->getMessage());
            }
            unset($interleaved);
            self::assertSame($firstTime, $index->checkpoint($containerSource)['timestamp']);
            new Collector($config, $index)->tick();
            self::assertCount(1, $index->query(new LogQuery(search: 'pending stderr before restart'))['items']);
            self::assertSame($thirdTime, $index->checkpoint($containerSource)['timestamp']);

            $gatewayConfiguration = new AgentConfiguration(array_replace($config->values, ['containerGroups' => [['labels' => ['com.docker.compose.project' => 'preview'], 'services' => ['web'], 'requestHost' => 'preview.baander.app']]]));
            $gatewayIndex = new LogIndex($this->directory.'/gateway.sqlite');
            $gateway = new Collector($gatewayConfiguration, $gatewayIndex);
            $otherTime = gmdate('Y-m-d\TH:i:s', time() + 4).'Z';
            $ownTime = gmdate('Y-m-d\TH:i:s', time() + 5).'Z';
            $otherRecord = $otherTime.' '.json_encode(['host' => 'other.baander.app', 'message' => 'other preview secret'])."\n";
            file_put_contents($payloadFile, "\x01\0\0\0".pack('N', strlen($otherRecord)).$otherRecord);
            $before = 0;
            $gateway->tick();
            self::assertSame($before, $gatewayIndex->checkpoint($containerSource)['sequence']);
            self::assertSame($otherTime, $gatewayIndex->checkpoint($containerSource)['timestamp']);
            self::assertTrue($gatewayIndex->query(new LogQuery())['coverage']['complete']);
            self::assertCount(0, $gatewayIndex->query(new LogQuery(search: 'other preview secret'))['items']);
            $ownRecord = $ownTime.' '.json_encode(['host' => 'preview.baander.app', 'message' => 'own preview marker'])."\n";
            $gatewayPayload = $otherRecord.$ownRecord;
            file_put_contents($payloadFile, "\x01\0\0\0".pack('N', strlen($gatewayPayload)).$gatewayPayload);
            $gateway->tick();
            self::assertSame($before + 1, $gatewayIndex->checkpoint($containerSource)['sequence']);
            self::assertCount(1, $gatewayIndex->query(new LogQuery(search: 'own preview marker'))['items']);
            file_put_contents($payloadFile, "\x03\0\0\0".pack('N', 1).'x');
            $gateway->tick();
            $sourceErrors = array_column($gatewayIndex->sources()['items'], 'issues', 'id');
            self::assertContains('Invalid Docker log frame.', $sourceErrors[$containerSource]);
            $currentSources = array_column($gatewayIndex->sources()['items'], null, 'id');
            self::assertFalse($currentSources[$containerSource]['available']);
            file_put_contents($payloadFile, "\x01\0\0\0".pack('N', strlen($gatewayPayload)).$gatewayPayload);
            $gateway->tick();
            $currentSources = array_column($gatewayIndex->sources()['items'], null, 'id');
            self::assertTrue($currentSources[$containerSource]['available']);
            self::assertSame('gap', $currentSources[$containerSource]['status']);
            file_put_contents($inventoryFile, 'removed');
            // The authoritative list reconciles on a collection cycle's own cadence, so a
            // restarted collector observes the removal on its first list.
            new Collector($gatewayConfiguration, $gatewayIndex)->tick();
            $currentSources = array_column($gatewayIndex->sources()['items'], null, 'id');
            self::assertFalse($currentSources[$containerSource]['available']);
            self::assertNotEmpty($gatewayIndex->query(new LogQuery(search: 'own preview marker'))['items']);
            file_put_contents($inventoryFile, 'present');
            new Collector($gatewayConfiguration, $gatewayIndex)->tick();
            $currentSources = array_column($gatewayIndex->sources()['items'], null, 'id');
            self::assertTrue($currentSources[$containerSource]['available']);
            $limitedIndex = new LogIndex($this->directory.'/limited.sqlite', maxStorageBytes: 1);
            try {
                new Collector($config, $limitedIndex)->tick();
                self::fail('The impossible index budget must suspend collection.');
            } catch (LogStorageLimitException) {
            }
            $limitedSources = array_column($limitedIndex->sources()['items'], null, 'id');
            self::assertTrue($limitedSources[$containerSource]['available']);
            self::assertSame('gap', $limitedSources[$containerSource]['status']);
            self::assertSame([], $limitedIndex->query(new LogQuery())['items']);
        } finally {
            \Swoole\Process::kill($pid, SIGTERM);
            pcntl_waitpid($pid, $status);
            unlink($socket);
        }
    }

    public function testIndependentAgentServesAuthenticatedReadsAndBoundedLocalCheckpointThenStopsOnSigterm(): void
    {
        if (!extension_loaded('swoole') || !extension_loaded('zip')) {
            self::markTestSkipped('Swoole and ZIP runtimes required.');
        }
        $written = gmdate('c', time() - 1);
        file_put_contents($this->directory.'/logs/app.log', "[$written] app.INFO: collected from a file\n");
        $zip = new \ZipArchive();
        $zip->open($this->directory.'/logs/rotated.zip', \ZipArchive::CREATE);
        $zip->addFromString('rotated.log', "[$written] app.INFO: collected from a ZIP archive\n");
        $zip->close();
        [$process, $port, $environment] = $this->startAgent();
        try {
            $curl = curl_init('http://127.0.0.1:'.$port.'/health');
            curl_setopt_array($curl, [CURLOPT_HTTPHEADER => ['Authorization: Bearer '.str_repeat('a', 40)], CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT_MS => 200]);
            // A request the listener accepts before the worker has built its index and protocol
            // gets a 503.
            $health = false;
            $deadline = microtime(true) + 5;
            while (microtime(true) < $deadline && (false === $health || 200 !== curl_getinfo($curl, CURLINFO_RESPONSE_CODE))) {
                $health = curl_exec($curl);
                if (false === $health || 200 !== curl_getinfo($curl, CURLINFO_RESPONSE_CODE)) {
                    usleep(50000);
                }
            }
            self::assertIsString($health, (string) file_get_contents($this->directory.'/stderr'));
            self::assertSame('local', json_decode($health, true)['node'] ?? null, $health);
            // The agent's own process reads both, so its role ini loads what collection needs.
            curl_setopt($curl, CURLOPT_URL, 'http://127.0.0.1:'.$port.'/entries');
            $collected = [];
            $deadline = microtime(true) + 10;
            while (microtime(true) < $deadline && count($collected) < 2) {
                $entries = curl_exec($curl);
                $collected = is_string($entries) ? array_column(json_decode($entries, true)['items'] ?? [], 'raw') : [];
                usleep(100000);
            }
            self::assertCount(2, $collected, (string) file_get_contents($this->directory.'/stderr'));
            self::assertStringContainsString('collected from a ZIP archive', implode('', $collected));
            // The command a retiring worker's containment runs inside the agent's container.
            $refused = new Process([PHP_BINARY, ...PhpRole::LogAgent->arguments(), dirname(__DIR__, 2).'/bin/log-agent.php', '--checkpoint', 'not-a-container', '--timeout=2'], env: $environment, timeout: 10);
            $refused->run();
            self::assertSame(1, $refused->getExitCode());
            self::assertStringContainsString('Final log collection incomplete. HTTP 422: Invalid checkpoint request.', $refused->getErrorOutput());
            $checkpoint = new Process([PHP_BINARY, ...PhpRole::LogAgent->arguments(), dirname(__DIR__, 2).'/bin/log-agent.php', '--checkpoint', 'abcdef123456', '--timeout=2'], env: $environment, timeout: 10);
            $checkpoint->run();
            self::assertSame(0, $checkpoint->getExitCode(), $checkpoint->getErrorOutput().(string) file_get_contents($this->directory.'/stderr'));
            self::assertTrue(json_decode($checkpoint->getOutput(), true)['complete']);

            // A worker still holding a live timer never drains its event loop, so Swoole would
            // force termination only after max_wait_time (3 s).
            $stopping = microtime(true);
            proc_terminate($process, SIGTERM);
            while (($status = proc_get_status($process))['running'] && microtime(true) - $stopping < 10) {
                usleep(20000);
            }
            $stopped = microtime(true) - $stopping;
            self::assertFalse($status['running']);
            self::assertLessThan(2.0, $stopped, 'SIGTERM must stop the agent once its event loop drains, not by forced termination: '.file_get_contents($this->directory.'/stderr'));
            self::assertSame(0, $status['exitcode']);
        } finally {
            if (proc_get_status($process)['running']) {
                proc_terminate($process, SIGKILL);
            }
            proc_close($process);
        }
    }

    public function testAFailedCollectionCycleNamesItsException(): void
    {
        if (!extension_loaded('swoole')) {
            self::markTestSkipped('Swoole runtime required.');
        }
        self::seedDiskStoreFarOverItsBudget($this->directory.'/logs.sqlite');
        [$process] = $this->startAgent(['maxStorageBytes' => 1048576, 'memoryRetentionBytes' => 262144]);
        try {
            $stderr = '';
            $deadline = microtime(true) + 10;
            while (microtime(true) < $deadline && !str_contains($stderr, 'Log collector cycle failed')) {
                usleep(50000);
                $stderr = (string) file_get_contents($this->directory.'/stderr');
            }
            self::assertMatchesRegularExpression('/^Log collector cycle failed: '.preg_quote(LogStorageLimitException::class, '/').': Log storage limit reached; [^\n]+$/m', $stderr);
        } finally {
            proc_terminate($process, SIGTERM);
            $stopping = microtime(true);
            while (proc_get_status($process)['running'] && microtime(true) - $stopping < 5) {
                usleep(20000);
            }
            if (proc_get_status($process)['running']) {
                proc_terminate($process, SIGKILL);
            }
            proc_close($process);
        }
    }

    /**
     * Starts the agent from the rendered service's command, so it runs from its role ini as deployed.
     * @param array<string, mixed> $settings
     * @return array{0: resource, 1: int, 2: array<string, string>} the process, its port and its environment
     */
    private function startAgent(array $settings = []): array
    {
        $reservation = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
        $address = stream_socket_get_name($reservation, false);
        $port = (int) substr(strrchr($address, ':'), 1);
        fclose($reservation);
        $configuration = array_replace($this->config()->values, ['listenHost' => '127.0.0.1', 'listenPort' => $port], $settings);
        $target = new Target('/usr/bin/docker', 'unix:///var/run/docker.sock', 'fixture-daemon', null, null);
        $service = LogCollection::service('baander:fixture', dirname(__DIR__, 2), $target, $this->directory, $configuration);
        $process = proc_open([PHP_BINARY, ...$service['command']], [0 => ['file', '/dev/null', 'r'], 1 => ['file', $this->directory.'/stdout', 'w'], 2 => ['file', $this->directory.'/stderr', 'w']], $pipes, null, array_replace(getenv(), $service['environment']));
        self::assertIsResource($process);

        return [$process, $port, $service['environment']];
    }

    public function testCheckpointCommandExitsNonZeroWhenNoAgentListens(): void
    {
        $reservation = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
        $address = stream_socket_get_name($reservation, false);
        $port = (int) substr(strrchr($address, ':'), 1);
        fclose($reservation);
        $configuration = json_encode(array_replace($this->config()->values, ['listenPort' => $port]), JSON_THROW_ON_ERROR);
        $checkpoint = new Process([PHP_BINARY, ...PhpRole::LogAgent->arguments(), dirname(__DIR__, 2).'/bin/log-agent.php', '--checkpoint', 'abcdef123456', '--timeout=1'], env: [EnvironmentVariable::BAANDER_LOG_AGENT_CONFIG => $configuration], timeout: 10);
        $checkpoint->run();
        self::assertSame(1, $checkpoint->getExitCode());
        self::assertStringContainsString('Final log collection incomplete.', $checkpoint->getErrorOutput());
    }

    public function testSteadyCyclesSkipRedundantDaemonReadsAndIndexWrites(): void
    {
        $socket = $this->directory.'/docker.sock';
        $listener = stream_socket_server('unix://'.$socket, $errno, $error);
        self::assertIsResource($listener);
        $id = str_repeat('a', 64);
        $requestsFile = $this->directory.'/daemon-requests';
        file_put_contents($requestsFile, '');
        $generationFile = $this->directory.'/daemon-generation';
        file_put_contents($generationFile, 'boot-a');
        $eventsFile = $this->directory.'/daemon-events';
        file_put_contents($eventsFile, '');
        $logsFile = $this->directory.'/daemon-logs';
        file_put_contents($logsFile, "\x01\0\0\0".pack('N', 0));
        $timestamp = gmdate('Y-m-d\TH:i:s').'.000000000Z';
        $pid = LogAgentStreamingDaemon::spawn($listener, [
            '/v1.45/info' => static fn(): string => json_encode(['ID' => 'expected-daemon']),
            '/v1.45/containers/json' => static fn(): string => json_encode([['Id' => $id]]),
            '/v1.45/containers/'.$id.'/json' => static fn(): string => json_encode(['Id' => $id, 'Name' => '/web', 'Config' => ['Labels' => ['com.docker.compose.project' => 'preview', 'com.docker.compose.service' => 'web'], 'Tty' => false], 'State' => ['StartedAt' => (string) file_get_contents($generationFile)], 'HostConfig' => ['LogConfig' => ['Type' => 'json-file']]]),
        ], $logsFile, $eventsFile, $requestsFile, $this->directory.'/daemon-stop');
        try {
            $config = new AgentConfiguration(array_replace($this->config()->values, ['dockerSocket' => $socket, 'expectedDaemonId' => 'expected-daemon', 'containerGroups' => [['labels' => ['com.docker.compose.project' => 'preview'], 'services' => ['web']]]]));
            $index = new LogIndex($this->directory.'/logs.sqlite');
            $collector = new Collector($config, $index);
            $collector->tick();
            $observer = new \SQLite3($this->directory.'/logs.sqlite', SQLITE3_OPEN_READONLY);
            $version = $observer->querySingle('PRAGMA data_version');
            $collector->tick();
            $collector->tick();
            self::assertSame($version, $observer->querySingle('PRAGMA data_version'), 'A steady cycle must not rewrite index rows.');
            $observer->close();
            $requested = array_count_values(file($requestsFile, FILE_IGNORE_NEW_LINES) ?: []);
            self::assertSame(1, $requested['/v1.45/info'] ?? 0, 'A steady cycle must not re-verify the daemon identity.');
            self::assertSame(1, $requested['/v1.45/containers/json'] ?? 0, 'The authoritative list runs once, not once per cycle.');
            self::assertSame(1, $requested['/v1.45/containers/'.$id.'/json'] ?? 0, 'A steady cycle must not re-inspect an unchanged container.');
            self::assertSame(1, $requested['/v1.45/events'] ?? 0, 'One followed event stream covers every cycle.');
            self::assertSame(1, $requested['/v1.45/containers/'.$id.'/logs'] ?? 0, 'One followed log stream covers every cycle.');

            // A record appended behind the stream arrives without a new request.
            $payload = $timestamp." streamed record\n";
            file_put_contents($logsFile, "\x01\0\0\0".pack('N', strlen($payload)).$payload, FILE_APPEND);
            usleep(150000);
            $collector->tick();
            $records = $index->query(new LogQuery())['items'];
            self::assertCount(1, $records);
            self::assertSame('streamed record', trim($records[0]['raw']));

            // An event behind the stream retires the cached inspect, so the new generation is observed.
            file_put_contents($eventsFile, json_encode(['time' => time(), 'Actor' => ['ID' => $id, 'Attributes' => []]])."\n");
            usleep(150000);
            file_put_contents($generationFile, 'boot-b');
            $collector->tick();
            $sources = array_column($index->sources()['items'], null, 'id');
            self::assertSame('boot-b', $sources[LogIndex::sourceId('local:container:'.$id)]['generation']);
            $requested = array_count_values(file($requestsFile, FILE_IGNORE_NEW_LINES) ?: []);
            self::assertSame(2, $requested['/v1.45/containers/'.$id.'/json'] ?? 0, 'A lifecycle event re-inspects the container.');
            self::assertSame(2, $requested['/v1.45/containers/'.$id.'/logs'] ?? 0, 'A generation change reconnects the log stream.');
            self::assertSame(1, $requested['/v1.45/events'] ?? 0, 'The event stream itself keeps running.');
        } finally {
            \Swoole\Process::kill($pid, SIGTERM);
            pcntl_waitpid($pid, $status);
            unlink($socket);
        }
    }

    public function testAStoppedContainersLogIsReadToItsEndOnceUntilTheContainerStartsAgain(): void
    {
        $socket = $this->directory.'/docker.sock';
        $listener = stream_socket_server('unix://'.$socket, $errno, $error);
        self::assertIsResource($listener);
        $id = str_repeat('e', 64);
        $requestsFile = $this->directory.'/daemon-requests';
        file_put_contents($requestsFile, '');
        $stateFile = $this->directory.'/daemon-state';
        file_put_contents($stateFile, json_encode(['StartedAt' => 'boot-a', 'Running' => false]));
        $eventsFile = $this->directory.'/daemon-events';
        file_put_contents($eventsFile, '');
        $logsFile = $this->directory.'/daemon-logs';
        file_put_contents($logsFile, self::framesSince(self::dockerLines(1, 3), '0'));
        $stopFile = $this->directory.'/daemon-stop';
        touch($stopFile);
        $pid = LogAgentStreamingDaemon::spawn($listener, [
            '/v1.45/info' => static fn (): string => json_encode(['ID' => 'expected-daemon']),
            '/v1.45/containers/json' => static fn (): string => json_encode([['Id' => $id]]),
            '/v1.45/containers/'.$id.'/json' => static fn (): string => json_encode(['Id' => $id, 'Config' => ['Labels' => ['com.docker.compose.project' => 'preview', 'com.docker.compose.service' => 'web'], 'Tty' => false], 'State' => json_decode((string) file_get_contents($stateFile), true), 'HostConfig' => ['LogConfig' => ['Type' => 'json-file']]]),
        ], $logsFile, $eventsFile, $requestsFile, $stopFile);
        fclose($listener);
        try {
            $index = new LogIndex($this->directory.'/logs.sqlite');
            $collector = new Collector(self::containerConfig($this->config(), $socket), $index);
            for ($cycle = 0; $cycle < 4; ++$cycle) {
                $collector->tick();
            }
            $opened = static fn (): int => array_count_values(file($requestsFile, FILE_IGNORE_NEW_LINES) ?: [])['/v1.45/containers/'.$id.'/logs'] ?? 0;
            $source = LogIndex::sourceId('local:container:'.$id);
            self::assertCount(3, self::records($index, $source));
            self::assertSame(1, $opened(), 'The log of a stopped container is not opened again.');
            file_put_contents($stateFile, json_encode(['StartedAt' => 'boot-b', 'Running' => true]));
            file_put_contents($eventsFile, json_encode(['time' => time(), 'Actor' => ['ID' => $id, 'Attributes' => []]])."\n");
            usleep(150000);
            $collector->tick();
            self::assertSame(2, $opened(), 'A restarted container is followed again.');
        } finally {
            self::stopDaemon($pid);
            unlink($socket);
        }
    }

    public function testAContainerTheDaemonNoLongerListsIsForgottenOnceItsRecordsHaveExpired(): void
    {
        $gone = str_repeat('9', 64);
        $source = LogIndex::sourceId('local:container:'.$gone);
        $gap = LogIndex::sourceId('local:checkpoint:'.$gone);
        $listed = str_repeat('8', 64);
        $index = new LogIndex($this->directory.'/logs.sqlite');
        foreach ([[$source, 'local:container:'.$gone, $gone], [LogIndex::sourceId('local:container:'.$listed), 'local:container:'.$listed, $listed]] as [$id, $name, $container]) {
            $index->upsertSource(['id' => $id, 'name' => $name, 'kind' => 'container', 'container' => $container, 'available' => false, 'finalCheckpoint' => true, 'status' => 'following', 'lastAttemptAt' => '2020-01-01T00:00:00+00:00']);
        }
        $index->upsertSource(['id' => $gap, 'name' => 'local:checkpoint:'.$gone, 'kind' => 'collector', 'available' => false, 'status' => 'gap', 'issues' => ['gap'], 'lastAttemptAt' => '2020-01-01T00:00:00+00:00']);
        $ids = static fn (): array => array_column($index->sourceItems(), 'id');
        // Without a daemon nothing says that a container is gone.
        new Collector(self::containerConfig($this->config(), $this->directory.'/missing.sock'), $index, sweepSeconds: 0.0)->tick();
        self::assertContains($source, $ids());
        self::assertContains($gap, $ids());
        $daemon = $this->stoppedContainer($listed, self::dockerLines(1, 1));
        try {
            new Collector($daemon['config'], $index, sweepSeconds: 0.0)->tick();
        } finally {
            self::stopDaemon($daemon['pid']);
        }
        self::assertNotContains($source, $ids());
        self::assertNotContains($gap, $ids());
        self::assertContains($daemon['source'], $ids());
    }

    public function testARetiredContainersRecordsOutliveTheContainerAndTheAgent(): void
    {
        $id = str_repeat('6', 64);
        $retired = $this->stoppedContainer($id, self::dockerLines(1, 50));
        $other = $this->stoppedContainer(str_repeat('7', 64), '');
        file_put_contents($retired['logs'], self::dockerLines(1, 50));
        $path = $this->directory.'/logs.sqlite';
        $disappeared = 'Container disappeared before a final collection could be verified.';
        try {
            $index = new LogIndex($path, memoryRetentionBytes: 4194304);
            $collector = new Collector($retired['config'], $index);
            $collector->tick($id, microtime(true) + 5);
            self::assertCount(50, self::rawLines($index, $retired['source']));
            self::assertFalse(self::sourceState($index, $retired['source'])['finalCheckpoint'], 'The records are still in memory only.');
            // An agent that dies here has lost them with the container, and says so.
            copy($path, $path.'.killed');
            copy($path.'-wal', $path.'.killed-wal');
            $killed = new LogIndex($path.'.killed', memoryRetentionBytes: 4194304);
            new Collector($other['config'], $killed)->tick();
            self::assertSame([], self::rawLines($killed, $retired['source']));
            self::assertContains($disappeared, self::sourceState($killed, $retired['source'])['issues']);

            // The daemon ends the event stream at once, so each cycle reads the stopped container again.
            for ($cycle = 0; $cycle < 2; ++$cycle) {
                $collector->tick();
                self::assertTrue(self::sourceState($index, $retired['source'])['finalCheckpoint']);
            }
            unset($collector, $index);
            $restarted = new LogIndex($path, memoryRetentionBytes: 4194304);
            new Collector($other['config'], $restarted)->tick();
            self::assertSame(array_map(self::dockerLine(...), range(1, 50)), self::rawLines($restarted, $retired['source']));
            self::assertNotContains($disappeared, self::sourceState($restarted, $retired['source'])['issues']);
        } finally {
            self::stopDaemon($retired['pid']);
            self::stopDaemon($other['pid']);
        }
    }

    public function testNeitherTheRemovalOfARetiredContainerNorAnOutageOfTheDaemonReportsAGap(): void
    {
        $id = str_repeat('6', 64);
        $retired = $this->stoppedContainer($id, self::dockerLines(1, 5));
        try {
            $index = new LogIndex($this->directory.'/logs.sqlite', memoryRetentionBytes: 4194304);
            $collector = new Collector($retired['config'], $index);
            $collector->tick($id, microtime(true) + 5);
            file_put_contents($this->directory.'/stopped-events', self::event('destroy', $id));
            touch($this->directory.'/stopped-removed');
            $collector->tick();
        } finally {
            self::stopDaemon($retired['pid']);
        }
        $collector->tick();

        self::assertSame('gap', self::sourceState($index, LogIndex::sourceId('local:docker'))['status']);
        $state = self::sourceState($index, $retired['source']);
        self::assertTrue($state['finalCheckpoint']);
        self::assertSame(['following', []], [$state['status'], $state['issues']]);
    }

    public function testACycleThatEndsEarlyStillReportsAContainerThatIsGoneBeforeItsFirstVisit(): void
    {
        $slow = $this->stoppedContainer(str_repeat('6', 64), self::dockerLines(1, 5), 0.2);
        $brief = str_repeat('7', 64);
        file_put_contents($this->directory.'/stopped-events', self::event('start', $brief));
        try {
            $index = new LogIndex($this->directory.'/logs.sqlite');
            $collector = new Collector($slow['config'], $index);
            $collector->tick(pause: static fn (): bool => true);
            self::assertArrayNotHasKey(LogIndex::sourceId('local:container:'.$brief), $index->sourceRows());
            unlink($this->directory.'/stopped-events');

            $collector->tick();

            self::assertSame('gap', self::sourceState($index, LogIndex::sourceId('local:container:'.$brief))['status']);
        } finally {
            self::stopDaemon($slow['pid']);
        }
    }

    public function testAStoppingAgentWaitsForAStoreOverItsBudgetToTakeItsRecords(): void
    {
        $path = $this->directory.'/logs.sqlite';
        self::seedDiskStoreFarOverItsBudget($path);
        $index = new LogIndex($path, maxStorageBytes: 1048576, memoryRetentionBytes: 262144);
        $index->upsertSource(['id' => 'container', 'name' => 'local:container:'.str_repeat('6', 64), 'kind' => 'container', 'container' => str_repeat('6', 64), 'status' => 'following', 'available' => true, 'issues' => []]);
        $index->append('container', 'boot', 1, new LogNormalizer()->normalize('last words', ['timestamp' => gmdate('c')]), ['sequence' => 1]);
        $reports = [];
        $loop = new CollectionLoop(new Collector($this->config(), $index), new CheckpointExchange($path), static function (\Throwable $error) use (&$reports): void {
            $reports[] = $error->getMessage();
        }, static function (): void {});

        // The first cycle knows the source, and the store takes nothing in yet.
        $loop->tick();
        self::assertSame(0, self::diskRows($path, 'container'));
        $reports = [];
        $loop->stop(20.0);

        self::assertSame(1, self::diskRows($path, 'container'));
        self::assertSame([], $reports);
    }

    public function testTheRecordsOfAContainerThatIsGoneLeaveTheInMemoryTierWithTheNextSweep(): void
    {
        $gone = $this->stoppedContainer(str_repeat('6', 64), self::dockerLines(1, 50));
        try {
            $index = new LogIndex($this->directory.'/logs.sqlite', memoryRetentionBytes: 4194304);
            $collector = new Collector($gone['config'], $index);
            for ($tick = 0; $tick < 20 && count(self::rawLines($index, $gone['source'])) < 50; ++$tick) {
                $collector->tick();
            }
        } finally {
            self::stopDaemon($gone['pid']);
        }
        self::assertSame(0, self::diskRows($this->directory.'/logs.sqlite', $gone['source']));
        $other = $this->stoppedContainer(str_repeat('7', 64), '');
        try {
            new Collector($other['config'], $index)->tick();
        } finally {
            self::stopDaemon($other['pid']);
        }
        self::assertSame(50, self::diskRows($this->directory.'/logs.sqlite', $gone['source']));
        self::assertFalse($index->inMemory($gone['source']));
    }

    public function testAnAgentStoppedBySigtermKeepsWhatItHeldOfAContainer(): void
    {
        if (!extension_loaded('swoole')) {
            self::markTestSkipped('The Swoole runtime is required.');
        }
        $daemon = $this->stoppedContainer(str_repeat('6', 64), self::dockerLines(1, 50));
        try {
            [$process, $port] = $this->startAgent([...$daemon['config']->values, 'memoryRetentionBytes' => 4194304]);
            try {
                $curl = curl_init('http://127.0.0.1:'.$port.'/entries?limit=500');
                curl_setopt_array($curl, [CURLOPT_HTTPHEADER => ['Authorization: Bearer '.str_repeat('a', 40)], CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT_MS => 1000]);
                $collected = 0;
                for ($deadline = microtime(true) + 15; microtime(true) < $deadline && $collected < 50; usleep(100000)) {
                    $entries = curl_exec($curl);
                    $collected = is_string($entries) ? count(json_decode($entries, true)['items'] ?? []) : 0;
                }
                self::assertSame(50, $collected, (string) file_get_contents($this->directory.'/stderr'));
                self::assertSame(0, self::diskRows($this->directory.'/logs.sqlite', $daemon['source']));
                proc_terminate($process, SIGTERM);
                for ($deadline = microtime(true) + 15; ($status = proc_get_status($process))['running'] && microtime(true) < $deadline; usleep(20000));
                self::assertFalse($status['running']);
                self::assertSame(0, $status['exitcode'], (string) file_get_contents($this->directory.'/stderr'));
                self::assertSame(50, self::diskRows($this->directory.'/logs.sqlite', $daemon['source']));
            } finally {
                if (proc_get_status($process)['running']) {
                    proc_terminate($process, SIGKILL);
                }
                proc_close($process);
            }
        } finally {
            self::stopDaemon($daemon['pid']);
        }
    }

    public function testAStreamSilentAtItsFirstReadKeepsCollectingAndDrainsToItsEnd(): void
    {
        $socket = $this->directory.'/docker.sock';
        $listener = stream_socket_server('unix://'.$socket, $errno, $error);
        self::assertIsResource($listener);
        $id = str_repeat('d', 64);
        $logsFile = $this->directory.'/daemon-logs';
        file_put_contents($logsFile, '');
        file_put_contents($this->directory.'/daemon-events', '');
        $stopFile = $this->directory.'/daemon-stop';
        $pid = LogAgentStreamingDaemon::spawn($listener, [
            '/v1.45/info' => static fn (): string => json_encode(['ID' => 'expected-daemon']),
            '/v1.45/containers/json' => static fn (): string => json_encode([['Id' => $id]]),
            '/v1.45/containers/'.$id.'/json' => static fn (): string => json_encode(['Id' => $id, 'Config' => ['Labels' => ['com.docker.compose.project' => 'preview', 'com.docker.compose.service' => 'web'], 'Tty' => false], 'State' => ['StartedAt' => 'boot'], 'HostConfig' => ['LogConfig' => ['Type' => 'json-file']]]),
        ], $logsFile, $this->directory.'/daemon-events', $this->directory.'/daemon-requests', $stopFile);
        $frame = static fn (string $line): string => "\x01\0\0\0".pack('N', strlen($line)).$line;
        try {
            $config = new AgentConfiguration(array_replace($this->config()->values, ['dockerSocket' => $socket, 'expectedDaemonId' => 'expected-daemon', 'containerGroups' => [['labels' => ['com.docker.compose.project' => 'preview'], 'services' => ['web']]]]));
            $index = new LogIndex($this->directory.'/logs.sqlite');
            $collector = new Collector($config, $index);
            // A container that has written nothing yet: the stream's first read window expires empty.
            $collector->tick();
            self::assertSame([], self::distinctLines($index));
            file_put_contents($logsFile, $frame(gmdate('Y-m-d\TH:i:s').".000000001Z written after a silent start\n"), FILE_APPEND);
            usleep(150000);
            $collector->tick();
            self::assertSame(['written after a silent start'], self::distinctLines($index), 'A stream whose first read window expired empty must go on reading.');

            // The final collection drains that same stream to the end the stopped container gives it.
            file_put_contents($logsFile, $frame(gmdate('Y-m-d\TH:i:s').".000000002Z written before the stop\n"), FILE_APPEND);
            touch($stopFile);
            $collector->tick($id, microtime(true) + 5);
            self::assertSame(['written after a silent start', 'written before the stop'], self::distinctLines($index));
            $sources = array_column($index->sources()['items'], null, 'id');
            self::assertTrue($sources[LogIndex::sourceId('local:container:'.$id)]['finalCheckpoint']);
        } finally {
            \Swoole\Process::kill($pid, SIGTERM);
            pcntl_waitpid($pid, $status);
            unlink($socket);
        }
    }

    public function testAContainerWhoseReadsWereRefusedReconnectsAsAGap(): void
    {
        $socket = $this->directory.'/docker.sock';
        $listener = stream_socket_server('unix://'.$socket, $errno, $error);
        self::assertIsResource($listener);
        $id = str_repeat('e', 64);
        $frame = static fn (string $line): string => "\x01\0\0\0".pack('N', strlen($line)).$line;
        $logsFile = $this->directory.'/daemon-logs';
        file_put_contents($logsFile, $frame(gmdate('Y-m-d\TH:i:s').".000000001Z collected before the refusal\n"));
        file_put_contents($this->directory.'/daemon-events', '');
        $pid = LogAgentStreamingDaemon::spawn($listener, [
            '/v1.45/info' => static fn (): string => json_encode(['ID' => 'expected-daemon']),
            '/v1.45/containers/json' => static fn (): string => json_encode([['Id' => $id]]),
            '/v1.45/containers/'.$id.'/json' => static fn (): string => json_encode(['Id' => $id, 'Config' => ['Labels' => ['com.docker.compose.project' => 'preview', 'com.docker.compose.service' => 'web'], 'Tty' => false], 'State' => ['StartedAt' => 'boot'], 'HostConfig' => ['LogConfig' => ['Type' => 'json-file']]]),
        ], $logsFile, $this->directory.'/daemon-events', $this->directory.'/daemon-requests', $this->directory.'/daemon-stop');
        $containerSource = LogIndex::sourceId('local:container:'.$id);
        $collected = static fn (LogIndex $index, string $search): int => count($index->query(new LogQuery(sources: [$containerSource], search: $search))['items']);
        try {
            $config = new AgentConfiguration(array_replace($this->config()->values, ['dockerSocket' => $socket, 'expectedDaemonId' => 'expected-daemon', 'containerGroups' => [['labels' => ['com.docker.compose.project' => 'preview'], 'services' => ['web']]]]));
            $index = new LogIndex($this->directory.'/logs.sqlite', memoryRetentionBytes: 262144);
            $collector = new Collector($config, $index);
            $collector->tick();
            self::assertSame(1, $collected($index, 'collected before the refusal'));
            self::fillTheInMemoryTier($index);
            file_put_contents($logsFile, $frame(gmdate('Y-m-d\TH:i:s').".000000002Z written while the tier was full\n"), FILE_APPEND);
            usleep(150000);
            $collector->tick();
            $refused = array_column($index->sources()['items'], null, 'id')[$containerSource];
            self::assertSame('gap', $refused['status']);
            self::assertTrue($refused['available']);
            self::assertStringContainsString('Log storage limit reached', implode(' ', $refused['issues']));
            $index->compact();
            $collector->tick();
            self::assertSame(1, $collected($index, 'written while the tier was full'));
            $reconnected = array_column($index->sources()['items'], null, 'id')[$containerSource];
            self::assertSame('gap', $reconnected['status']);
            self::assertContains('Docker reconnect retention cannot prove uninterrupted history.', $reconnected['issues']);
        } finally {
            \Swoole\Process::kill($pid, SIGTERM);
            pcntl_waitpid($pid, $status);
            unlink($socket);
        }
    }

    public function testAStreamThatEndsReconnectsInTheSameProcessWithoutReplayingItsBoundary(): void
    {
        $socket = $this->directory.'/docker.sock';
        $listener = stream_socket_server('unix://'.$socket, $errno, $error);
        self::assertIsResource($listener);
        $id = str_repeat('b', 64);
        $frame = static fn (string $line): string => "\x01\0\0\0".pack('N', strlen($line)).$line;
        // One timestamp for every line: the fixture daemon ignores since, so dockerd's inclusive
        // cursor re-delivers exactly these lines on a reconnect.
        $timestamp = gmdate('Y-m-d\TH:i:s').'.000000001Z';
        $logsFile = $this->directory.'/daemon-logs';
        file_put_contents($logsFile, $frame($timestamp." first line\n").$frame($timestamp." second line\n"));
        file_put_contents($this->directory.'/daemon-events', '');
        $stopFile = $this->directory.'/daemon-stop';
        $pid = LogAgentStreamingDaemon::spawn($listener, [
            '/v1.45/info' => static fn (): string => json_encode(['ID' => 'expected-daemon']),
            '/v1.45/containers/json' => static fn (): string => json_encode([['Id' => $id]]),
            '/v1.45/containers/'.$id.'/json' => static fn (): string => json_encode(['Id' => $id, 'Config' => ['Labels' => ['com.docker.compose.project' => 'preview', 'com.docker.compose.service' => 'web'], 'Tty' => false], 'State' => ['StartedAt' => 'boot'], 'HostConfig' => ['LogConfig' => ['Type' => 'json-file']]]),
        ], $logsFile, $this->directory.'/daemon-events', $this->directory.'/daemon-requests', $stopFile);
        $containerSource = LogIndex::sourceId('local:container:'.$id);
        $lines = static fn (LogIndex $index): array => array_map(static fn (array $item): string => trim($item['raw']), $index->query(new LogQuery(limit: 500, order: 'asc'))['items']);
        $replays = static fn (LogIndex $index): int => count(array_filter($index->query(new LogQuery(limit: 500))['items'], static fn (array $item): bool => isset($item['extra']['collectionReplay'])));
        $issues = static fn (LogIndex $index): array => array_column($index->sources()['items'], null, 'id')[$containerSource]['issues'];
        try {
            $config = new AgentConfiguration(array_replace($this->config()->values, ['dockerSocket' => $socket, 'expectedDaemonId' => 'expected-daemon', 'containerGroups' => [['labels' => ['com.docker.compose.project' => 'preview'], 'services' => ['web']]]]));
            $index = new LogIndex($this->directory.'/logs.sqlite');
            $collector = new Collector($config, $index);
            $collector->tick();
            // The daemon closes the followed stream, and the next cycle reconnects from the
            // checkpoint the drained session left.
            touch($stopFile);
            usleep(250000);
            $collector->tick();
            unlink($stopFile);
            file_put_contents($logsFile, $frame($timestamp." third line\n"), FILE_APPEND);
            $collector->tick();
            self::assertSame(['first line', 'second line', 'third line'], $lines($index), 'A reconnect inside one process skips the boundary it already collected.');
            self::assertSame(self::distinctLines($index), $lines($index));
            self::assertSame(0, $replays($index));
            self::assertNotContains('Docker reconnect retention cannot prove uninterrupted history.', $issues($index));

            // A new process never connected this source, so its first session replays the boundary.
            $restarted = new Collector($config, $index);
            $restarted->tick();
            self::assertSame(3, $replays($index));
            self::assertContains('Docker reconnect retention cannot prove uninterrupted history.', $issues($index));

            // Rotation while the stream was closed takes the boundary away: a reconnect inside the
            // process reports it, as a restarted one does.
            touch($stopFile);
            usleep(250000);
            $restarted->tick();
            unlink($stopFile);
            $later = gmdate('Y-m-d\TH:i:s', time() + 1).'.000000001Z';
            file_put_contents($logsFile, $frame($later." written after the rotation\n"));
            $restarted->tick();
            self::assertContains('written after the rotation', $lines($index));
            self::assertContains('Docker replay boundary is missing; retained history may have rotated.', $issues($index));
        } finally {
            \Swoole\Process::kill($pid, SIGTERM);
            pcntl_waitpid($pid, $status);
            unlink($socket);
        }
    }

    public function testARestartReadsAgainTheFileRecordsThatNeverSpilled(): void
    {
        $now = time();
        $path = $this->directory.'/logs/app.log';
        $lines = array_map(static fn (int $number): string => sprintf('[%s] app.INFO: line %d GET /api/library/tracks/%s request_id=%s session=%s', gmdate('c', $now), $number, hash('xxh128', 'track'.$number), hash('xxh128', 'request'.$number), hash('xxh128', 'session'.$number)), range(1, 300));
        file_put_contents($path, implode("\n", $lines)."\n");
        $index = new LogIndex($this->directory.'/logs.sqlite', memoryRetentionBytes: 262144);
        // The tier refuses the file part-way, and the cycle's sweep spills a quarter of it.
        new Collector($this->config(), $index)->tick();
        $reader = new \SQLite3($this->directory.'/logs.sqlite', SQLITE3_OPEN_READONLY);
        $spilled = (int) $reader->querySingle('SELECT COUNT(*) FROM logs');
        $reader->close();
        self::assertGreaterThan(0, $spilled);
        self::assertLessThan(100, $spilled, 'The spill leaves records in memory.');
        $index = null;
        $restarted = new LogIndex($this->directory.'/logs.sqlite', memoryRetentionBytes: 262144);
        new Collector($this->config(), $restarted)->tick('abcdef123456');
        $source = LogIndex::sourceId('local:file:'.$path);
        $collected = self::rawLines($restarted, $source);
        sort($collected);
        sort($lines);
        self::assertSame($lines, $collected, 'The records the tier held when the agent stopped are read again, and only those.');
        self::assertNotContains(self::FILE_GENERATION_CHANGED, self::sourceState($restarted, $source)['issues']);
    }

    public function testARestartAfterASpillInsideAFilesFirst256BytesKeepsItsGeneration(): void
    {
        $path = $this->directory.'/logs/app.log';
        // Every record starts inside the 256 bytes whose hash detects a replaced file.
        $lines = array_map(static fn (int $number): string => sprintf('2026-12-15T10:00:%02dZ a', $number), range(1, 10));
        file_put_contents($path, implode("\n", $lines)."\n");
        $source = LogIndex::sourceId('local:file:'.$path);
        $index = new LogIndex($this->directory.'/logs.sqlite', memoryRetentionBytes: 262144);
        $index->upsertSource(['id' => 'filler', 'status' => 'following']);
        // The first of the tier's blocks, 4 KiB of records each, ends among the file's records.
        $filler = str_repeat('f', 1200);
        $index->append('filler', 'boot', 0, new LogNormalizer()->normalize($filler, ['timestamp' => gmdate('c')]));
        new Collector($this->config(), $index)->tick();
        $generation = $index->checkpoint($source)['generation'];
        $refused = false;
        for ($sequence = 1; $sequence <= 50 && !$refused; ++$sequence) {
            $text = str_repeat(hash('xxh128', 'filler'.$sequence), 2500);
            try {
                $index->append('filler', 'boot', $sequence, new LogNormalizer()->normalize($text, ['timestamp' => gmdate('c')]));
            } catch (LogStorageLimitException) {
                $refused = true;
            }
        }
        self::assertTrue($refused, 'The filler reached the tier\'s budget.');
        $index->compact(1);
        $index = null;
        $spilled = self::diskRows($this->directory.'/logs.sqlite', $source);
        self::assertGreaterThan(0, $spilled);
        self::assertLessThan(9, $spilled, 'The spill leaves some of the file\'s records in memory.');
        $restarted = new LogIndex($this->directory.'/logs.sqlite', memoryRetentionBytes: 262144);
        new Collector($this->config(), $restarted)->tick('abcdef123456');
        $collected = self::rawLines($restarted, $source);
        sort($collected);
        self::assertSame($lines, $collected, 'The restart reads on from the last record on disk.');
        $state = self::sourceState($restarted, $source);
        self::assertSame('following', $state['status']);
        self::assertNotContains(self::FILE_GENERATION_CHANGED, $state['issues']);
        self::assertSame($generation, $restarted->checkpoint($source)['generation']);
    }

    public function testAFinalCollectionPastTheInMemoryHeadroomReportsACollectionGap(): void
    {
        $index = new LogIndex($this->directory.'/logs.sqlite', memoryRetentionBytes: 262144, finalCollectionHeadroomBytes: 65536);
        $collector = new Collector($this->config(), $index);
        self::fillTheInMemoryTier($index);
        // A retiring worker's tail several times the headroom.
        $lines = array_map(static fn (int $number): string => sprintf('[%s] app.INFO: retiring line %d %s', gmdate('c'), $number, hash('xxh128', 'retiring'.$number)), range(1, 2000));
        file_put_contents($this->directory.'/logs/app.log', implode("\n", $lines)."\n");
        $exchange = new CheckpointExchange($this->directory.'/logs.sqlite');
        $request = $exchange->request('abcdef123456', 5.0);
        $exchange->process($collector);
        self::assertSame(['complete' => false, 'containerId' => 'abcdef123456', 'error' => 'Final collection failed; a collection gap remains.'], $exchange->result($request));
        $gap = array_find($index->sources()['items'], static fn (array $source): bool => 'local:checkpoint:abcdef123456' === $source['name']);
        self::assertSame('gap', $gap['status'] ?? null);
    }

    public function testAStorageSweepNamesEachDistinctFailure(): void
    {
        $path = $this->directory.'/logs.sqlite';
        self::seedDiskStoreFarOverItsBudget($path);
        $collector = new Collector($this->config(), new LogIndex($path, maxStorageBytes: 1048576), sweepSeconds: 0.0);
        // Another connection's write transaction outlasts the busy timeout of the prune that has an
        // expired record to delete, and keeps the size check from truncating the WAL: two steps
        // fail, each its own way.
        $writer = new \SQLite3($path);
        $writer->exec("UPDATE logs SET timestamp='2020-01-01T00:00:00.000000Z' WHERE seq=1");
        $writer->exec('BEGIN IMMEDIATE');
        try {
            $collector->tick();
            self::fail('A sweep behind another writer fails.');
        } catch (\Throwable $error) {
            self::assertStringContainsString('database is locked', $error->getMessage());
            self::assertStringContainsString('an active reader prevents WAL reclamation', $error->getMessage());
        } finally {
            $writer->exec('ROLLBACK');
            $writer->close();
        }
    }

    public function testARestartAfterAPartialSpillResumesAtTheLastContainerRecordOnDisk(): void
    {
        $id = str_repeat('1', 64);
        $total = 1500;
        $daemon = $this->stoppedContainer($id, self::dockerLines(1, $total));
        try {
            [$spilled, $lastSpilled] = $this->collectThenSpillPart($daemon['config'], $daemon['source'], $total);
            $restarted = new LogIndex($this->directory.'/logs.sqlite', memoryRetentionBytes: 4194304);
            // The restarted collector reads with the same one-second window per cycle.
            $collector = new Collector($daemon['config'], $restarted);
            for ($tick = 0; $tick < 20 && count(self::rawLines($restarted, $daemon['source'])) < $total + 1; ++$tick) {
                $collector->tick();
            }
            $since = self::logCursors($daemon['requests']);
            self::assertSame(DockerClient::timestampCursor($lastSpilled), end($since), 'The restart resumes at the last record on disk.');
            $collected = self::rawLines($restarted, $daemon['source']);
            self::assertCount($total, array_unique($collected));
            self::assertCount($total + 1, $collected, 'The restart collects that record once more, and none of the '.($spilled - 1).' before it.');
            $replays = [];
            foreach (self::records($restarted, $daemon['source']) as $record) {
                if (isset($record['extra']['collectionReplay'])) {
                    $replays[] = trim($record['raw']);
                }
            }
            self::assertSame([self::dockerLine($spilled)], $replays, 'Only that record is marked as a replay.');
        } finally {
            self::stopDaemon($daemon['pid']);
        }
    }

    public function testRotationWhileTheAgentWasStoppedAfterAPartialSpillReportsTheMissingBoundary(): void
    {
        $id = str_repeat('2', 64);
        $total = 1500;
        $daemon = $this->stoppedContainer($id, self::dockerLines(1, $total));
        try {
            [$spilled] = $this->collectThenSpillPart($daemon['config'], $daemon['source'], $total);
            // While the agent is stopped, rotation takes the last record on disk and the 200 after it.
            file_put_contents($daemon['logs'], self::dockerLines($spilled + 201, $total));
            $restarted = new LogIndex($this->directory.'/logs.sqlite', memoryRetentionBytes: 4194304);
            // Each tick reads the reconnect for a 50 ms window, so on a throttled runner its first
            // records, and the boundary check they allow, can arrive a tick or more later.
            $collector = new Collector($daemon['config'], $restarted);
            $missingBoundary = 'Docker replay boundary is missing; retained history may have rotated.';
            for ($tick = 0; $tick < 20 && !in_array($missingBoundary, self::sourceState($restarted, $daemon['source'])['issues'], true); ++$tick) {
                $collector->tick();
            }
            self::assertContains($missingBoundary, self::sourceState($restarted, $daemon['source'])['issues']);
        } finally {
            self::stopDaemon($daemon['pid']);
        }
    }

    public function testAFirstCatchUpLargerThanTheTierAdvancesAcrossItsRefusals(): void
    {
        $id = str_repeat('3', 64);
        // Several times what the tier holds; each cycle readmits about a quarter of the tier.
        $total = 4000;
        $daemon = $this->stoppedContainer($id, self::dockerLines(1, $total));
        $last = strtok(self::dockerLines($total, $total), ' ');
        try {
            $index = new LogIndex($this->directory.'/logs.sqlite', memoryRetentionBytes: 1048576);
            // Each cycle sweeps, so each refusal is followed by a spill that makes room. The catch-up
            // reconnects after every refusal, about twenty times, and each tick reads for a 50 ms
            // window, so a reconnect whose first records come late spends several ticks without any.
            $collector = new Collector($daemon['config'], $index, sweepSeconds: 0.0);
            for ($tick = 0; $tick < 120 && ($index->checkpoint($daemon['source'])['timestamp'] ?? '') < $last; ++$tick) {
                $collector->tick();
            }
            self::assertSame($last, $index->checkpoint($daemon['source'])['timestamp'] ?? null, 'The catch-up reaches the last line.');
            $since = self::logCursors($daemon['requests']);
            self::assertGreaterThan(1, count($since), 'The tier refused the catch-up at least once.');
            // Every cursor after the first has ten digits of seconds and nine of nanoseconds, so
            // their strings order as their values.
            for ($request = 1; $request < count($since); ++$request) {
                self::assertGreaterThan(0, strcmp($since[$request], $since[$request - 1]), 'Each reconnect resumes past the previous one: '.implode(', ', $since));
            }
            $collected = self::rawLines($index, $daemon['source']);
            self::assertCount($total, array_unique($collected));
            self::assertLessThanOrEqual($total + count($since) - 1, count($collected), 'Each reconnect collects again only the record its checkpoint names.');
        } finally {
            self::stopDaemon($daemon['pid']);
        }
    }

    public function testExcludedGatewayRecordsNoteEachConditionOnce(): void
    {
        $id = str_repeat('4', 64);
        $lines = '';
        for ($number = 1; $number <= 300; ++$number) {
            $lines .= self::dockerTimestamp($number).' '.json_encode(['host' => 'other.baander.app', 'message' => 'other '.$number])."\n";
            $lines .= self::dockerTimestamp($number).' '.json_encode(['message' => 'unattributed '.$number])."\n";
        }
        $daemon = $this->stoppedContainer($id, $lines, requestHost: 'preview.baander.app');
        try {
            $collector = new Collector($daemon['config'], new LogIndex($this->directory.'/logs.sqlite'));
            $dockerProgress = new \ReflectionProperty(Collector::class, 'dockerProgress');
            $progress = static fn (): array => $dockerProgress->getValue($collector)[$daemon['source']] ?? ['limitations' => [], 'issues' => []];
            // Each tick reads the stream for a 50 ms window, so on a throttled runner the first
            // records can arrive a tick or more later.
            for ($tick = 0; $tick < 20 && ([] === $progress()['limitations'] || [] === $progress()['issues']); ++$tick) {
                $collector->tick();
            }
            self::assertSame(['Gateway collection is restricted to the configured request host.'], array_values($progress()['limitations']));
            self::assertSame(['Gateway records without an attributable request host are excluded.'], array_values($progress()['issues']));
        } finally {
            self::stopDaemon($daemon['pid']);
        }
    }

    public function testAMissingBoundaryIsNotedOncePerSession(): void
    {
        $socket = $this->directory.'/docker.sock';
        $listener = stream_socket_server('unix://'.$socket, $errno, $error);
        self::assertIsResource($listener);
        $id = str_repeat('5', 64);
        $frame = static fn (string $line): string => "\x01\0\0\0".pack('N', strlen($line)).$line;
        $logsFile = $this->directory.'/daemon-logs';
        file_put_contents($logsFile, $frame(gmdate('Y-m-d\TH:i:s').".000000001Z first line\n"));
        file_put_contents($this->directory.'/daemon-events', '');
        $stopFile = $this->directory.'/daemon-stop';
        $pid = LogAgentStreamingDaemon::spawn($listener, [
            '/v1.45/info' => static fn (): string => json_encode(['ID' => 'expected-daemon']),
            '/v1.45/containers/json' => static fn (): string => json_encode([['Id' => $id]]),
            '/v1.45/containers/'.$id.'/json' => static fn (): string => json_encode(['Id' => $id, 'Config' => ['Labels' => ['com.docker.compose.project' => 'preview', 'com.docker.compose.service' => 'web'], 'Tty' => false], 'State' => ['StartedAt' => 'boot'], 'HostConfig' => ['LogConfig' => ['Type' => 'json-file']]]),
        ], $logsFile, $this->directory.'/daemon-events', $this->directory.'/daemon-requests', $stopFile);
        $source = LogIndex::sourceId('local:container:'.$id);
        try {
            $collector = new Collector(self::containerConfig($this->config(), $socket), new LogIndex($this->directory.'/logs.sqlite'));
            $collector->tick();
            touch($stopFile);
            usleep(250000);
            $collector->tick();
            unlink($stopFile);
            // Rotation took the boundary record; the reconnect then settles drain after drain.
            file_put_contents($logsFile, $frame(gmdate('Y-m-d\TH:i:s', time() + 1).".000000001Z after rotation\n"));
            $progress = new \ReflectionProperty(Collector::class, 'dockerProgress');
            for ($tick = 0; $tick < 4; ++$tick) {
                $collector->tick();
                self::assertSame(['Docker replay boundary is missing; retained history may have rotated.'], array_values($progress->getValue($collector)[$source]['issues']));
            }
        } finally {
            \Swoole\Process::kill($pid, SIGTERM);
            pcntl_waitpid($pid, $status);
            unlink($socket);
        }
    }

    public function testAReconnectWhoseFirstReadWaitsOnDockerdFindsItsBoundary(): void
    {
        $id = str_repeat('6', 64);
        // dockerd seeks to the cursor before it sends a record, and the seek outlasts a read window.
        $daemon = $this->stoppedContainer($id, self::dockerLines(1, 3), bodyDelay: 0.3);
        try {
            $index = new LogIndex($this->directory.'/logs.sqlite');
            $collector = new Collector($daemon['config'], $index);
            $collector->tick();
            usleep(400000);
            $collector->tick();
            self::assertSame(3, $index->checkpoint($daemon['source'])['sequence'] ?? null, 'The first session drained the stopped container.');
            // The reconnect's first drain ends on an empty window before the boundary arrives.
            $collector->tick();
            self::assertSame('following', self::sourceState($index, $daemon['source'])['status']);
            usleep(400000);
            $collector->tick();
            $state = self::sourceState($index, $daemon['source']);
            self::assertSame('following', $state['status']);
            self::assertSame([], $state['issues']);
            self::assertSame(3, count(self::rawLines($index, $daemon['source'])));
        } finally {
            self::stopDaemon($daemon['pid']);
        }
    }

    public function testAStreamThatEndedWithoutRecordsReconnectsUncertain(): void
    {
        $id = str_repeat('7', 64);
        $daemon = $this->stoppedContainer($id, self::dockerLines(1, 3));
        try {
            $index = new LogIndex($this->directory.'/logs.sqlite');
            $collector = new Collector($daemon['config'], $index);
            $collector->tick();
            // Rotation empties the log, so the reconnect ends cleanly with nothing delivered.
            file_put_contents($daemon['logs'], '');
            // Each tick reads a session for a 50 ms window, so on a throttled runner the first
            // session's end and the reconnect each take a tick or more longer.
            $missingBoundary = 'Docker replay boundary is missing; retained history may have rotated.';
            for ($tick = 0; $tick < 20 && !in_array($missingBoundary, self::sourceState($index, $daemon['source'])['issues'], true); ++$tick) {
                $collector->tick();
            }
            self::assertContains($missingBoundary, self::sourceState($index, $daemon['source'])['issues']);
            file_put_contents($daemon['logs'], self::dockerLines(4, 4));
            for ($tick = 0; $tick < 20 && !in_array(self::dockerLine(4), self::rawLines($index, $daemon['source']), true); ++$tick) {
                $collector->tick();
            }
            self::assertContains('Docker reconnect retention cannot prove uninterrupted history.', self::sourceState($index, $daemon['source'])['issues']);
            self::assertContains(self::dockerLine(4), self::rawLines($index, $daemon['source']));
        } finally {
            self::stopDaemon($daemon['pid']);
        }
    }

    /** Ten minutes before the first use, well inside retention, and a microsecond apart, which Docker's nanosecond cursor tells apart. */
    private static function dockerTimestamp(int $number): string
    {
        static $base = null;
        $base ??= time() - 600;

        return gmdate('Y-m-d\TH:i:s', $base).sprintf('.%09dZ', $number * 1000);
    }

    private static function dockerLine(int $number): string
    {
        return 'docker line '.$number.' '.hash('xxh128', 'a'.$number).' '.hash('xxh128', 'b'.$number);
    }

    /** @return string the lines from $from to $to as a Docker log with timestamps writes them */
    private static function dockerLines(int $from, int $to): string
    {
        $lines = '';
        for ($number = $from; $number <= $to; ++$number) {
            $lines .= self::dockerTimestamp($number).' '.self::dockerLine($number)."\n";
        }

        return $lines;
    }

    private static function containerConfig(AgentConfiguration $base, string $socket, ?string $requestHost = null): AgentConfiguration
    {
        $group = ['labels' => ['com.docker.compose.project' => 'preview'], 'services' => ['web']];
        if (null !== $requestHost) {
            $group['requestHost'] = $requestHost;
        }

        return new AgentConfiguration(array_replace($base->values, ['dockerSocket' => $socket, 'expectedDaemonId' => 'expected-daemon', 'containerGroups' => [$group], 'fileRoots' => []]));
    }

    /**
     * A forked dockerd for one stopped container: /logs answers the frames of the log lines at or
     * after its since cursor and closes, after the headers and an optional delay; the inspect, the
     * list and /info answer for the container. Each connection gets a process of its own, so a
     * body the collector has not read yet holds no other request.
     * @return array{pid:int,config:AgentConfiguration,source:string,logs:string,requests:string}
     */
    private function stoppedContainer(string $id, string $lines, float $bodyDelay = 0.0, ?string $requestHost = null): array
    {
        $socket = $this->directory.'/docker-'.substr($id, 0, 8).'.sock';
        $logsFile = $this->directory.'/stopped-logs';
        $requestsFile = $this->directory.'/stopped-requests';
        $eventsFile = $this->directory.'/stopped-events';
        $removedFile = $this->directory.'/stopped-removed';
        file_put_contents($logsFile, $lines);
        file_put_contents($requestsFile, '');
        $listener = stream_socket_server('unix://'.$socket, $errno, $error);
        self::assertIsResource($listener);
        $inspect = json_encode(['Id' => $id, 'Config' => ['Labels' => ['com.docker.compose.project' => 'preview', 'com.docker.compose.service' => 'web'], 'Tty' => false], 'State' => ['StartedAt' => 'boot', 'Running' => false], 'HostConfig' => ['LogConfig' => ['Type' => 'json-file']]]);
        $pid = pcntl_fork();
        if (0 === $pid) {
            // A daemon its test left behind ends after a minute without a request.
            for ($idleSince = microtime(true); microtime(true) - $idleSince < 60;) {
                while (pcntl_waitpid(-1, $status, WNOHANG) > 0) {
                }
                $connection = @stream_socket_accept($listener, 1);
                if (!is_resource($connection)) {
                    continue;
                }
                $idleSince = microtime(true);
                if (0 !== pcntl_fork()) {
                    fclose($connection);
                    continue;
                }
                $request = '';
                while (!str_contains($request, "\r\n\r\n") && !feof($connection)) {
                    $request .= (string) fread($connection, 8192);
                }
                $uri = explode(' ', trim((string) strtok($request, "\r\n")))[1] ?? '';
                $path = (string) parse_url($uri, PHP_URL_PATH);
                parse_str((string) parse_url($uri, PHP_URL_QUERY), $parameters);
                file_put_contents($requestsFile, $uri."\n", FILE_APPEND);
                $logs = str_ends_with($path, '/logs');
                $removed = is_file($removedFile);
                $body = match (true) {
                    '/v1.45/info' === $path => json_encode(['ID' => 'expected-daemon']),
                    '/v1.45/events' === $path => is_file($eventsFile) ? (string) file_get_contents($eventsFile) : '',
                    '/v1.45/containers/json' === $path => json_encode($removed ? [] : [['Id' => $id]]),
                    $removed => null,
                    $logs => self::framesSince((string) file_get_contents($logsFile), (string) ($parameters['since'] ?? '0')),
                    '/v1.45/containers/'.$id.'/json' === $path => $inspect,
                    default => null,
                };
                stream_set_blocking($connection, true);
                fwrite($connection, 'HTTP/1.0 '.(null === $body ? '404 Not Found' : '200 OK')."\r\nContent-Length: ".strlen($body ??= '')."\r\n\r\n");
                if ($logs && $bodyDelay > 0) {
                    usleep((int) ($bodyDelay * 1000000));
                }
                for ($offset = 0; $offset < strlen($body);) {
                    $written = fwrite($connection, substr($body, $offset, 65536));
                    if (false === $written || 0 === $written) {
                        break;
                    }
                    $offset += $written;
                }
                fclose($connection);
                // A forked copy of the test process ends without running its shutdown.
                posix_kill(posix_getpid(), SIGKILL);
            }
            posix_kill(posix_getpid(), SIGKILL);
        }
        fclose($listener);

        return ['pid' => $pid, 'config' => self::containerConfig($this->config(), $socket, $requestHost), 'source' => LogIndex::sourceId('local:container:'.$id), 'logs' => $logsFile, 'requests' => $requestsFile];
    }

    /** dockerd's since cursor is inclusive and compares seconds and nanoseconds. */
    private static function event(string $action, string $container): string
    {
        return json_encode(['Type' => 'container', 'Action' => $action, 'time' => time(), 'Actor' => ['ID' => $container, 'Attributes' => ['com.docker.compose.project' => 'preview', 'com.docker.compose.service' => 'web']]])."\n";
    }

    private static function framesSince(string $lines, string $since): string
    {
        $frames = '';
        [$seconds, $nanoseconds] = explode('.', $since) + [1 => ''];
        $cursor = [(int) $seconds, str_pad($nanoseconds, 9, '0')];
        foreach (explode("\n", $lines) as $line) {
            if ('' === $line) {
                continue;
            }
            [$lineSeconds, $lineNanoseconds] = explode('.', DockerClient::timestampCursor((string) strtok($line, ' ')));
            if ([(int) $lineSeconds, $lineNanoseconds] >= $cursor) {
                $frames .= "\x01\0\0\0".pack('N', strlen($line) + 1).$line."\n";
            }
        }

        return $frames;
    }

    private static function stopDaemon(int $pid): void
    {
        posix_kill($pid, SIGKILL);
        pcntl_waitpid($pid, $status);
    }

    /** @return list<string> the since cursor of every log request, in order */
    private static function logCursors(string $requestsFile): array
    {
        $cursors = [];
        foreach (file($requestsFile, FILE_IGNORE_NEW_LINES) ?: [] as $uri) {
            if (str_contains((string) parse_url($uri, PHP_URL_PATH), '/logs')) {
                parse_str((string) parse_url($uri, PHP_URL_QUERY), $parameters);
                $cursors[] = (string) ($parameters['since'] ?? '');
            }
        }

        return $cursors;
    }

    /**
     * Collects the container's lines into the tier, lets another source fill it, spills part of it
     * and closes the index, as an agent stop does.
     * @return array{0:int,1:string} how many of the container's records reached disk, and the timestamp of the last
     */
    private function collectThenSpillPart(AgentConfiguration $config, string $source, int $total): array
    {
        $index = new LogIndex($this->directory.'/logs.sqlite', memoryRetentionBytes: 4194304);
        // A regular cycle reads a container stream for at most one second and the next cycle
        // continues the same session, so a loaded host collects the log over several cycles.
        $collector = new Collector($config, $index);
        for ($tick = 0; $tick < 20 && ($index->checkpoint($source)['sequence'] ?? 0) < $total; ++$tick) {
            $collector->tick();
        }
        self::assertSame($total, $index->checkpoint($source)['sequence'] ?? null, 'The container session collected every line.');
        // The collector holds the index, which the agent stop below closes.
        unset($collector);
        self::fillTheInMemoryTier($index);
        $index->compact();
        $index = null;
        $spilled = self::diskRows($this->directory.'/logs.sqlite', $source);
        self::assertGreaterThan(0, $spilled);
        self::assertLessThan($total, $spilled, 'The spill leaves some of the container\'s records in memory.');
        $reader = new \SQLite3($this->directory.'/logs.sqlite', SQLITE3_OPEN_READONLY);
        try {
            $statement = $reader->prepare('SELECT MAX(timestamp) FROM logs WHERE source_id=:source');
            $statement->bindValue(':source', $source);
            $last = (string) $statement->execute()->fetchArray(SQLITE3_NUM)[0];
        } finally {
            $reader->close();
        }

        return [$spilled, $last];
    }

    private static function diskRows(string $path, string $source): int
    {
        $reader = new \SQLite3($path, SQLITE3_OPEN_READONLY);
        try {
            $statement = $reader->prepare('SELECT COUNT(*) FROM logs WHERE source_id=:source');
            $statement->bindValue(':source', $source);

            return (int) $statement->execute()->fetchArray(SQLITE3_NUM)[0];
        } finally {
            $reader->close();
        }
    }

    /** @return list<array<string, mixed>> every record of the source across both tiers, oldest first, duplicates included */
    private static function records(LogIndex $index, string $source): array
    {
        $records = [];
        $cursor = null;
        do {
            $page = $index->query(new LogQuery(sources: [$source], limit: 500, cursor: $cursor, order: 'asc'));
            array_push($records, ...$page['items']);
            $cursor = $page['nextCursor'];
        } while (null !== $cursor);

        return $records;
    }

    /** @return list<string> */
    private static function rawLines(LogIndex $index, string $source): array
    {
        return array_map(static fn (array $record): string => trim($record['raw']), self::records($index, $source));
    }

    /** @return array<string, mixed> */
    private static function sourceState(LogIndex $index, string $source): array
    {
        return array_column($index->sources()['items'], null, 'id')[$source];
    }

    public function testARestartedTierSavesTheCheckpointsOfAKnownContainer(): void
    {
        $socket = $this->directory.'/docker.sock';
        $listener = stream_socket_server('unix://'.$socket, $errno, $error);
        self::assertIsResource($listener);
        $id = str_repeat('f', 64);
        $frame = static fn (string $line): string => "\x01\0\0\0".pack('N', strlen($line)).$line;
        $logsFile = $this->directory.'/daemon-logs';
        file_put_contents($logsFile, $frame(gmdate('Y-m-d\TH:i:s').".000000001Z collected before the restart\n"));
        file_put_contents($this->directory.'/daemon-events', '');
        $pid = LogAgentStreamingDaemon::spawn($listener, [
            '/v1.45/info' => static fn (): string => json_encode(['ID' => 'expected-daemon']),
            '/v1.45/containers/json' => static fn (): string => json_encode([['Id' => $id]]),
            '/v1.45/containers/'.$id.'/json' => static fn (): string => json_encode(['Id' => $id, 'Config' => ['Labels' => ['com.docker.compose.project' => 'preview', 'com.docker.compose.service' => 'web'], 'Tty' => false], 'State' => ['StartedAt' => 'boot'], 'HostConfig' => ['LogConfig' => ['Type' => 'json-file']]]),
        ], $logsFile, $this->directory.'/daemon-events', $this->directory.'/daemon-requests', $this->directory.'/daemon-stop');
        $containerSource = LogIndex::sourceId('local:container:'.$id);
        try {
            $config = new AgentConfiguration(array_replace($this->config()->values, ['dockerSocket' => $socket, 'expectedDaemonId' => 'expected-daemon', 'containerGroups' => [['labels' => ['com.docker.compose.project' => 'preview'], 'services' => ['web']]]]));
            new Collector($config, new LogIndex($this->directory.'/logs.sqlite', memoryRetentionBytes: 262144))->tick();
            // The restarted agent knows the container from the disk store's source row.
            $restarted = new LogIndex($this->directory.'/logs.sqlite', memoryRetentionBytes: 262144);
            file_put_contents($logsFile, $frame(gmdate('Y-m-d\TH:i:s').".000000002Z collected after the restart\n"), FILE_APPEND);
            new Collector($config, $restarted)->tick();
            self::assertSame(['collected before the restart', 'collected after the restart'], self::distinctLines($restarted));
            $source = array_column($restarted->sources()['items'], null, 'id')[$containerSource];
            self::assertNotContains('Cannot save a checkpoint for an unknown log source.', $source['issues']);
            self::assertNotNull($restarted->checkpoint($containerSource), 'The tier holds the restarted session\'s checkpoint.');
        } finally {
            \Swoole\Process::kill($pid, SIGTERM);
            pcntl_waitpid($pid, $status);
            unlink($socket);
        }
    }

    /** @return list<string> the distinct collected lines, oldest first */
    private static function distinctLines(LogIndex $index): array
    {
        return $index->query(new LogQuery(limit: 500, order: 'asc'))['items']
            |> (static fn (array $items): array => array_map(static fn (array $item): string => trim($item['raw']), $items))
            |> array_unique(...)
            |> array_values(...);
    }

    public function testTheHeartbeatRowAloneRefreshesItsTimestamps(): void
    {
        $socket = $this->directory.'/docker.sock';
        $listener = stream_socket_server('unix://'.$socket, $errno, $error);
        self::assertIsResource($listener);
        $pid = pcntl_fork();
        if (0 === $pid) {
            while ($connection = @stream_socket_accept($listener, 10)) {
                $request = fgets($connection);
                while (false !== ($header = fgets($connection)) && "\r\n" !== $header) {
                }
                $path = (string) parse_url(explode(' ', $request)[1] ?? '', PHP_URL_PATH);
                $body = match ($path) {
                    '/v1.45/info' => json_encode(['ID' => 'expected-daemon']),
                    '/v1.45/containers/json' => '[]',
                    '/v1.45/events' => '',
                    default => '{}',
                };
                fwrite($connection, "HTTP/1.0 200 OK\r\nContent-Length: ".strlen($body)."\r\n\r\n".$body);
                fclose($connection);
            }
            exit(0);
        }
        fclose($listener);
        try {
            file_put_contents($this->directory.'/logs/app.log', '['.gmdate('c')."] app.INFO: record\n");
            $config = new AgentConfiguration(array_replace($this->config()->values, ['dockerSocket' => $socket, 'expectedDaemonId' => 'expected-daemon', 'containerGroups' => [['labels' => ['com.docker.compose.project' => 'preview']]]]));
            $index = new LogIndex($this->directory.'/logs.sqlite');
            $collector = new Collector($config, $index, heartbeatSeconds: 0.3);
            $collector->tick();
            $collector->tick();
            $observer = new \SQLite3($this->directory.'/logs.sqlite', SQLITE3_OPEN_READONLY);
            $read = static function (string $id) use ($observer): ?string {
                $statement = $observer->prepare('SELECT payload FROM sources WHERE id=:id');
                $statement->bindValue(':id', $id, SQLITE3_TEXT);
                $payload = $statement->execute()->fetchArray(SQLITE3_ASSOC)['payload'] ?? null;

                return is_string($payload) ? (json_decode($payload, true)['lastAttemptAt'] ?? null) : null;
            };
            $daemonRow = LogIndex::sourceId('local:docker');
            $fileRow = LogIndex::sourceId('local:file:'.$this->directory.'/logs/app.log');
            $daemonBefore = $read($daemonRow);
            $fileBefore = $read($fileRow);
            self::assertNotNull($daemonBefore);
            // lastAttemptAt has second granularity, so the heartbeat is observed by waiting for
            // the row's string to move, not by sleeping a fixed span.
            $deadline = microtime(true) + 5;
            $advanced = false;
            while (!$advanced && microtime(true) < $deadline) {
                usleep(100000);
                $collector->tick();
                $advanced = $read($daemonRow) !== $daemonBefore;
            }
            self::assertTrue($advanced, 'The heartbeat row must refresh its attempt timestamp on the cadence.');
            self::assertSame($fileBefore, $read($fileRow), 'An unchanged source row must not be rewritten to refresh timestamps.');
            $observer->close();
        } finally {
            \Swoole\Process::kill($pid, SIGTERM);
            pcntl_waitpid($pid, $status);
            unlink($socket);
        }
    }

    public function testRetirementFailureFileMakesCoverageIncomplete(): void
    {
        file_put_contents($this->directory.'/logs/collection-gaps.jsonl', json_encode(['timestamp' => gmdate('c'), 'level' => 'warning', 'message' => 'Final collection failed', 'coverage' => 'gap'])."\n");
        $index = new LogIndex($this->directory.'/logs.sqlite');
        new Collector($this->config(), $index)->tick('abcdef123456');
        self::assertFalse($index->query(new LogQuery())['coverage']['complete']);
        self::assertSame('gap', $index->sources()['items'][0]['status']);
    }

    public function testStableFileGraceFlushesLatestRecordAndMarksLateContinuation(): void
    {
        $path = $this->directory.'/logs/app.log';
        $now = time();
        $firstTime = gmdate('c', $now - 2);
        $nextTime = gmdate('c', $now - 1);
        file_put_contents($path, "[$firstTime] app.ERROR: first\n  initial frame\n");
        $index = new LogIndex($this->directory.'/logs.sqlite');
        $collector = new Collector($this->config(), $index);
        $collector->tick();
        self::assertCount(0, $index->query(new LogQuery())['items']);
        usleep(1100000);
        $collector->tick();
        $records = $index->query(new LogQuery())['items'];
        self::assertCount(1, $records);
        self::assertStringContainsString('initial frame', $records[0]['raw']);
        file_put_contents($path, "  delayed frame\n[$nextTime] app.INFO: next\n", FILE_APPEND);
        $collector->tick();
        $records = $index->query(new LogQuery())['items'];
        self::assertCount(2, $records);
        $fragments = array_filter($records, static fn (array $record): bool => isset($record['extra']['collectionFragment'])) |> array_values(...);
        self::assertCount(1, $fragments);
        self::assertSame(0, $fragments[0]['extra']['collectionFragment']['previousSequence']);
        self::assertStringContainsString('delayed frame', $fragments[0]['raw']);
    }

    public function testMissingRootsRecoverAndOptionalRootsDoNotFailFinalCollection(): void
    {
        $required = $this->directory.'/required';
        $optional = $this->directory.'/optional';
        $configuration = new AgentConfiguration(array_replace($this->config()->values, ['fileRoots' => [['path' => $required, 'service' => 'web'], ['path' => $optional, 'service' => 'execution', 'optional' => true]]]));
        $index = new LogIndex($this->directory.'/logs.sqlite');
        $collector = new Collector($configuration, $index);
        $collector->tick();
        self::assertFalse($index->sources()['coverage']['complete']);
        mkdir($required);
        $collector->tick('abcdef123456');
        self::assertTrue($index->sources()['coverage']['complete']);
        $sources = array_column($index->sources()['items'], null, 'service');
        self::assertTrue($sources['web']['available']);
        self::assertFalse($sources['execution']['available']);
        mkdir($optional);
        $collector->tick();
        $sources = array_column($index->sources()['items'], null, 'service');
        self::assertTrue($sources['execution']['available']);
    }

    public function testUnchangedMultiMemberArchiveHashesOnceAndReplacementIsImported(): void
    {
        if (!extension_loaded('zip')) {
            self::markTestSkipped('ZIP runtime required.');
        }
        $path = $this->directory.'/logs/archive.zip';
        $zip = new \ZipArchive();
        $zip->open($path, \ZipArchive::CREATE);
        $zip->addFromString('one.log', "first member\n");
        $zip->addFromString('two.log', "second member\n");
        $zip->close();
        $hashes = 0;
        $index = new LogIndex($this->directory.'/logs.sqlite');
        $collector = new Collector($this->config(), $index, static function (string $file) use (&$hashes): string {
            ++$hashes;
            return hash_file('xxh128', $file);
        });
        $collector->tick();
        self::assertSame(1, $hashes);
        self::assertCount(2, $index->query(new LogQuery())['items']);
        $collector->tick();
        self::assertSame(1, $hashes);
        $zip->open($path);
        $zip->addFromString('one.log', "updated member\n");
        $zip->close();
        touch($path, time() + 2);
        $collector->tick();
        self::assertSame(2, $hashes);
        self::assertCount(4, $index->query(new LogQuery())['items']);
        $archiveBytes = file_get_contents($path);
        unlink($path);
        $collector->tick();
        self::assertSame([false, false], array_column($index->sources()['items'], 'available'));
        self::assertCount(4, $index->query(new LogQuery())['items']);
        file_put_contents($path, $archiveBytes);
        touch($path, time() + 4);
        $collector->tick();
        self::assertSame([true, true], array_column($index->sources()['items'], 'available'));
        self::assertCount(4, $index->query(new LogQuery())['items']);
    }

    public function testAgentChannelsUseAListAndRejectLegacyOrMalformedSelections(): void
    {
        $index = new LogIndex($this->directory.'/logs.sqlite');
        $source = LogIndex::sourceId('channel-fixture');
        $index->upsertSource(['id' => $source, 'status' => 'following']);
        foreach (['app', 'security', 'messenger'] as $sequence => $channel) {
            $record = new LogNormalizer()->normalize(json_encode(['message' => 'channel fixture', 'channel' => $channel]));
            $index->append($source, 'boot', $sequence, $record);
        }
        $protocol = new AgentProtocol($this->config(), $index);
        $token = 'Bearer '.str_repeat('a', 40);
        [$status, $payload] = $protocol->handle('GET', '/entries', ['channels' => ['app', 'security']], $token);
        self::assertSame(200, $status);
        self::assertCount(2, $payload['items']);
        self::assertSame(['app', 'messenger', 'security'], $protocol->handle('GET', '/sources', [], $token)[1]['channels']);
        foreach ([['channel' => 'app'], ['channels' => 'app,security'], ['channels' => ['named' => 'app']], ['channels' => [['app']]]] as $query) {
            self::assertSame(422, $protocol->handle('GET', '/entries', $query, $token)[0]);
        }
    }

    public function testFileAvailabilityIsIndependentOfRetainedCoverageGap(): void
    {
        $path = $this->directory.'/logs/collection-gaps.jsonl';
        file_put_contents($path, json_encode(['timestamp' => gmdate('c'), 'message' => 'retirement gap', 'coverage' => 'gap'])."\n");
        $index = new LogIndex($this->directory.'/logs.sqlite');
        $collector = new Collector($this->config(), $index);
        $collector->tick('abcdef123456');
        $source = $index->sources()['items'][0];
        self::assertSame('gap', $source['status']);
        self::assertTrue($source['available']);
        unlink($path);
        $collector->tick();
        self::assertFalse($index->sources()['items'][0]['available']);
        self::assertCount(1, $index->query(new LogQuery())['items']);
        file_put_contents($path, json_encode(['timestamp' => gmdate('c'), 'message' => 'retirement gap', 'coverage' => 'gap'])."\n");
        $collector->tick('abcdef123456');
        self::assertTrue($index->sources()['items'][0]['available']);
        self::assertSame('gap', $index->sources()['items'][0]['status']);
        $collector->finalGap('abcdef123456');
        $synthetic = array_filter($index->sources()['items'], static fn (array $item): bool => 'collector' === $item['kind']) |> array_values(...);
        self::assertFalse($synthetic[0]['available']);
    }

    public function testRemovedZipMemberBecomesUnavailableWhileRetainedRecordsRemainQueryable(): void
    {
        $path = $this->directory.'/logs/members.zip';
        $zip = new \ZipArchive();
        $zip->open($path, \ZipArchive::CREATE);
        $zip->addFromString('kept.log', "kept record\n");
        $zip->addFromString('removed.log', "retained removed-member record\n");
        $zip->close();
        $index = new LogIndex($this->directory.'/logs.sqlite');
        $collector = new Collector($this->config(), $index);
        $collector->tick();
        $members = array_column($index->sources()['items'], null, 'member');
        $removedId = $members['removed.log']['id'];
        self::assertTrue($members['removed.log']['available']);
        $zip->open($path);
        $zip->deleteName('removed.log');
        $zip->close();
        touch($path, time() + 2);
        $collector->tick();
        $members = array_column($index->sources()['items'], null, 'member');
        self::assertTrue($members['kept.log']['available']);
        self::assertFalse($members['removed.log']['available']);
        self::assertCount(1, $index->query(new LogQuery(sources: [$removedId]))['items']);
        $zip->open($path);
        $zip->addFromString('removed.log', "restored member record\n");
        $zip->close();
        touch($path, time() + 4);
        $collector->tick();
        $members = array_column($index->sources()['items'], null, 'member');
        self::assertTrue($members['removed.log']['available']);
        self::assertCount(2, $index->query(new LogQuery(sources: [$removedId]))['items']);
    }

    public function testOlderStoredSourceMetadataGetsAvailabilityWithoutGuessingFromGap(): void
    {
        $index = new LogIndex($this->directory.'/logs.sqlite');
        $present = $this->directory.'/logs/present.log';
        $missing = $this->directory.'/logs/missing.log';
        file_put_contents($present, "present record\n");
        foreach ([$present, $missing] as $path) {
            $identity = 'local:file:'.$path;
            $index->upsertSource(['id' => LogIndex::sourceId($identity), 'name' => $identity, 'kind' => 'file', 'status' => 'gap', 'issues' => ['Historic gap.']]);
        }
        $checkpointId = LogIndex::sourceId('local:checkpoint:abcdef123456');
        $index->upsertSource(['id' => $checkpointId, 'name' => 'local:checkpoint:abcdef123456', 'kind' => 'collector', 'status' => 'gap']);
        new Collector($this->config(), $index)->tick('abcdef123456');
        $sources = array_column($index->sources()['items'], null, 'id');
        self::assertTrue($sources[LogIndex::sourceId('local:file:'.$present)]['available']);
        self::assertSame('gap', $sources[LogIndex::sourceId('local:file:'.$present)]['status']);
        self::assertFalse($sources[LogIndex::sourceId('local:file:'.$missing)]['available']);
        self::assertFalse($sources[$checkpointId]['available']);
        self::assertNotContains(null, array_column($sources, 'available'));
    }

    public function testOriginAvailabilityRefreshesBeforeDockerBacklogWork(): void
    {
        $file = $this->directory.'/logs/ready.log';
        $archive = $this->directory.'/logs/ready.log.gz';
        file_put_contents($file, "readable file\n");
        file_put_contents($archive, gzencode("readable archive\n"));
        $member = new ArchiveReader()->members($archive)[0];
        $fileId = LogIndex::sourceId('local:file:'.$file);
        $archiveId = LogIndex::sourceId('local:file:'.$archive.':member:'.$member);
        $index = new LogIndex($this->directory.'/logs.sqlite');
        $index->upsertSource(['id' => $fileId, 'name' => 'local:file:'.$file, 'kind' => 'file', 'status' => 'gap', 'issues' => ['Historic gap.']]);
        $index->upsertSource(['id' => $archiveId, 'name' => basename($archive).':'.$member, 'kind' => 'archive', 'member' => $member, 'status' => 'archived']);
        unset($index);
        $socket = $this->directory.'/slow-daemon.sock';
        $listener = stream_socket_server('unix://'.$socket, $errno, $error);
        self::assertIsResource($listener);
        $config = new AgentConfiguration(array_replace($this->config()->values, ['dockerSocket' => $socket, 'expectedDaemonId' => 'daemon', 'containerGroups' => [['labels' => ['com.docker.compose.project' => 'preview']]]]));
        $pid = pcntl_fork();
        if (0 === $pid) {
            fclose($listener);
            new Collector($config, new LogIndex($this->directory.'/logs.sqlite'))->tick();
            exit(0);
        }
        $reaped = false;
        try {
            $connection = stream_socket_accept($listener, 3);
            self::assertIsResource($connection);
            $index = new LogIndex($this->directory.'/logs.sqlite', true);
            $sources = array_column($index->sources()['items'], null, 'id');
            self::assertTrue($sources[$fileId]['available']);
            self::assertSame('gap', $sources[$fileId]['status']);
            self::assertTrue($sources[$archiveId]['available']);
            self::assertSame($archive, $sources[$archiveId]['originPath']);
            self::assertNull($sources[$fileId]['lastCollectedAt']);
            $body = '{"ID":"wrong-daemon"}';
            fwrite($connection, "HTTP/1.0 200 OK\r\nContent-Length: ".strlen($body)."\r\n\r\n".$body);
            fclose($connection);
            pcntl_waitpid($pid, $status);
            $reaped = true;
            self::assertSame(0, pcntl_wexitstatus($status));
        } finally {
            if (!$reaped) {
                \Swoole\Process::kill($pid, SIGTERM);
                pcntl_waitpid($pid, $status);
            }
            fclose($listener);
        }
    }

    public function testStorageLimitKeepsReadableFileAndArchiveAvailableWhileCatchingUp(): void
    {
        file_put_contents($this->directory.'/logs/limited.log', "first record\nsecond record\n");
        file_put_contents($this->directory.'/logs/limited.log.gz', gzencode("archive record\n"));
        $index = new LogIndex($this->directory.'/logs.sqlite', maxStorageBytes: 1);
        $collector = new Collector($this->config(), $index);
        try {
            $collector->tick();
            self::fail('The intentionally impossible index budget must suspend collection.');
        } catch (LogStorageLimitException) {
        }
        self::assertSame([], $index->query(new LogQuery())['items']);
        foreach ($index->sources()['items'] as $source) {
            self::assertTrue($source['available']);
            self::assertSame('catching_up', $source['status']);
            self::assertStringContainsString('Log storage limit reached', implode(' ', $source['issues']));
            self::assertNull($source['originError']);
        }
        try {
            $collector->tick();
            self::fail('The intentionally impossible index budget must suspend collection.');
        } catch (LogStorageLimitException) {
        }
        self::assertSame([], $index->query(new LogQuery())['items']);
        foreach ($index->sources()['items'] as $source) {
            self::assertTrue($source['available']);
        }
    }

    public function testTheDockerProxyPassesTheFiveReadsAndRefusesEveryOtherCall(): void
    {
        $daemon = $this->directory.'/daemon.sock';
        $proxy = $this->directory.'/proxy.sock';
        $requests = $this->directory.'/daemon-requests';
        $listener = stream_socket_server('unix://'.$daemon, $errno, $error);
        self::assertIsResource($listener);
        $id = str_repeat('d', 64);
        $pid = pcntl_fork();
        if (0 === $pid) {
            while ($connection = @stream_socket_accept($listener, 20)) {
                $request = (string) fgets($connection);
                while (false !== ($header = fgets($connection)) && "\r\n" !== $header) {
                }
                file_put_contents($requests, trim($request)."\n", FILE_APPEND);
                $path = (string) parse_url(explode(' ', $request)[1] ?? '', PHP_URL_PATH);
                // The event and followed log streams are endless: no length, closed by the daemon.
                if (str_ends_with($path, '/events') || str_ends_with($path, '/logs')) {
                    fwrite($connection, "HTTP/1.0 200 OK\r\nContent-Type: application/octet-stream\r\n\r\nfirst;");
                    usleep(300_000);
                    fwrite($connection, 'second;');
                } else {
                    $body = json_encode(['Path' => $path]);
                    fwrite($connection, "HTTP/1.0 200 OK\r\nContent-Type: application/json\r\nContent-Length: ".strlen($body)."\r\n\r\n".$body);
                }
                fclose($connection);
            }
            exit(0);
        }
        fclose($listener);
        file_put_contents($this->directory.'/nginx.conf', LogCollection::proxyConfiguration($daemon, $proxy));
        $nginx = new Process(['nginx', '-c', $this->directory.'/nginx.conf', '-p', $this->directory]);
        $nginx->start();
        try {
            for ($attempt = 0; $attempt < 100 && !file_exists($proxy); ++$attempt) {
                usleep(20_000);
            }
            self::assertFileExists($proxy, $nginx->getErrorOutput());
            $client = new DockerClient($proxy);

            self::assertSame(['Path' => '/v1.45/info'], $client->json('/info'));
            self::assertSame(['Path' => '/v1.45/containers/json'], $client->json('/containers/json?all=1&filters=%7B%7D'));
            self::assertSame(['Path' => '/v1.45/containers/'.$id.'/json'], $client->json('/containers/'.$id.'/json'));
            self::assertSame('first;second;', implode('', iterator_to_array($client->chunks('/events?since=1&until=2'), false)));
            self::assertSame('first;second;', implode('', iterator_to_array($client->chunks('/containers/'.$id.'/logs?follow=1&stdout=1&stderr=1&timestamps=1'), false)));

            foreach ([
                'POST /v1.45/containers/create',
                'DELETE /v1.45/containers/'.$id,
                'POST /v1.45/containers/'.$id.'/exec',
                'POST /v1.45/containers/'.$id.'/start',
                'POST /v1.45/containers/'.$id.'/json',
                'GET /v1.45/containers/'.$id.'/attach/ws',
                'GET /v1.45/containers/'.$id.'/export',
                'GET /v1.45/containers/'.$id.'/archive?path=/',
                'GET /v1.45/images/json',
                'GET /v1.45/containers/'.$id.'%2Fexport%3F/json',
                // proxy_pass sends the decoded $uri, so a control character would reach the
                // daemon's request line.
                'GET /v1.45/containers/'.$id.'/json%0A',
                'GET /v1.45/info%0A',
                'GET /v1.45/containers/'.$id.'/logs%0D%0A',
                'GET /v1.45/containers/'.$id.'/%2e%2e/%2e%2e/images/json',
                'GET /v1.45/containers/json/%2E%2E/%2E%2E/%2E%2E/_ping',
                'GET /v1.45/containers/'.$id.'/json/%2e%2e%2f%2e%2e%2fexport',
            ] as $call) {
                self::assertSame('403', $this->proxyStatus($proxy, $call), $call);
            }
            // nginx rejects a decoded NUL and a dot segment above the root while parsing the URI.
            foreach ([
                'GET /v1.45/containers/'.$id.'/json%00',
                'GET /v1.45/events%00',
                'GET /v1.45/%2e%2e/%2e%2e/info',
            ] as $call) {
                self::assertSame('400', $this->proxyStatus($proxy, $call), $call);
            }
            // nginx matches and forwards the normalized path, so an encoded segment cannot
            // reach a path other than the one the allow list matched.
            self::assertSame('200', $this->proxyStatus($proxy, 'GET /v1.45/containers/'.$id.'/x/..%2Fjson'));
        } finally {
            $nginx->stop(1);
            posix_kill($pid, SIGTERM);
            pcntl_waitpid($pid, $status);
        }
        $received = file($requests, FILE_IGNORE_NEW_LINES) ?: [];
        self::assertSame([
            'GET /v1.45/info HTTP/1.0',
            'GET /v1.45/containers/json?all=1&filters=%7B%7D HTTP/1.0',
            'GET /v1.45/containers/'.$id.'/json HTTP/1.0',
            'GET /v1.45/events?since=1&until=2 HTTP/1.0',
            'GET /v1.45/containers/'.$id.'/logs?follow=1&stdout=1&stderr=1&timestamps=1 HTTP/1.0',
            'GET /v1.45/containers/'.$id.'/json HTTP/1.0',
        ], $received);
    }

    private function proxyStatus(string $socket, string $call): string
    {
        $stream = stream_socket_client('unix://'.$socket, $errno, $error, 5);
        self::assertIsResource($stream);
        fwrite($stream, $call." HTTP/1.0\r\nHost: docker\r\nContent-Length: 0\r\n\r\n");
        $status = (string) fgets($stream);
        fclose($stream);

        return explode(' ', $status)[1] ?? '';
    }
}
