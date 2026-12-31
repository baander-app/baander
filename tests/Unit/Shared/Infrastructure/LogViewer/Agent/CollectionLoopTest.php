<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Infrastructure\LogViewer\Agent;

use App\Shared\Application\LogViewer\LogQuery;
use App\Shared\Infrastructure\LogViewer\Agent\AgentConfiguration;
use App\Shared\Infrastructure\LogViewer\Agent\CheckpointExchange;
use App\Shared\Infrastructure\LogViewer\Agent\CollectionLoop;
use App\Shared\Infrastructure\LogViewer\Agent\Collector;
use App\Shared\Infrastructure\LogViewer\LogIndex;
use App\Shared\Infrastructure\LogViewer\LogNormalizer;
use App\Shared\Infrastructure\LogViewer\LogStorageLimitException;
use App\Tests\Fixtures\Swoole\CoroutineProbe;
use PHPUnit\Framework\TestCase;

final class CollectionLoopTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/baander-collection-loop-'.(random_bytes(8) |> bin2hex(...));
        mkdir($this->directory.'/logs', 0700, true);
    }

    protected function tearDown(): void
    {
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->directory, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($this->directory);
    }

    public function testATickDuringACycleThatWaitsStartsNoSecondCycle(): void
    {
        file_put_contents($this->directory.'/logs/old.log.gz', gzencode("2026-12-13T12:00:00Z archived\n"));
        // The archive's hash stands in for a Docker read that waits: the cycle suspends in it, past
        // the second after which the next cycle is due.
        $script = <<<'PHP'
            require $argv[1];
            $directory = $argv[2];
            $config = new App\Shared\Infrastructure\LogViewer\Agent\AgentConfiguration(['nodeId' => 'local', 'databasePath' => $directory.'/logs.sqlite', 'tokenFile' => $directory.'/token', 'checkpointTokenFile' => $directory.'/checkpoint-token', 'fileRoots' => [['path' => $directory.'/logs', 'service' => 'web']]]);
            $running = $most = $cycles = 0;
            $wait = static function () use (&$running, &$most, &$cycles): string {
                ++$cycles;
                $most = max($most, ++$running);
                Swoole\Coroutine::sleep(1.3);
                --$running;

                return 'generation';
            };
            Swoole\Coroutine\run(static function () use ($config, $directory, $wait): void {
                $loop = new App\Shared\Infrastructure\LogViewer\Agent\CollectionLoop(new App\Shared\Infrastructure\LogViewer\Agent\Collector($config, new App\Shared\Infrastructure\LogViewer\LogIndex($directory.'/logs.sqlite'), $wait), new App\Shared\Infrastructure\LogViewer\Agent\CheckpointExchange($directory.'/logs.sqlite'), static function (Throwable $error): void {
                    echo $error->getMessage();
                }, static fn (): bool => Swoole\Coroutine::sleep(0.001));
                for ($tick = 0; $tick < 6; ++$tick) {
                    Swoole\Coroutine::create($loop->tick(...));
                    Swoole\Coroutine::sleep(0.25);
                }
            });
            echo json_encode(['cycles' => $cycles, 'most' => $most]);
            PHP;
        $process = CoroutineProbe::create(['-r', $script, '--', dirname(__DIR__, 6).'/vendor/autoload.php', $this->directory]);
        $process->mustRun();
        self::assertSame(['cycles' => 1, 'most' => 1], json_decode($process->getOutput(), true), $process->getOutput());
    }

    public function testAFailedCycleIsReportedAndTheNextOneRuns(): void
    {
        $path = $this->directory.'/logs.sqlite';
        $config = new AgentConfiguration(['nodeId' => 'local', 'databasePath' => $path, 'tokenFile' => $this->directory.'/token', 'checkpointTokenFile' => $this->directory.'/checkpoint-token', 'fileRoots' => []]);
        // An empty store is larger than this budget, so every cycle's size check fails.
        $collector = new Collector($config, new LogIndex($path, maxStorageBytes: 4096));
        $failures = [];
        $loop = new CollectionLoop($collector, new CheckpointExchange($path), static function (\Throwable $error) use (&$failures): void {
            $failures[] = $error::class;
        }, static function (): void {});
        $loop->tick();
        $loop->tick();
        self::assertSame([LogStorageLimitException::class], $failures, 'The next cycle is due a second later.');
        usleep(1010000);
        $loop->tick();
        self::assertSame([LogStorageLimitException::class, LogStorageLimitException::class], $failures);
    }

    public function testABacklogMakesWayForAPendingCheckpointAndResumesWhereItStopped(): void
    {
        $lines = array_map(static fn (int $number): string => sprintf('[%s] app.INFO: line %d %s', gmdate('c'), $number, str_repeat(hash('xxh128', 'line'.$number), 8)), range(1, 3000));
        file_put_contents($this->directory.'/logs/app.log', implode("\n", $lines)."\n");
        $exchange = new CheckpointExchange($this->directory.'/logs.sqlite');
        $index = new LogIndex($this->directory.'/logs.sqlite', memoryRetentionBytes: 67108864);
        $request = null;
        $yields = 0;
        $loop = $this->loop($index, static function () use ($exchange, &$request, &$yields): void {
            ++$yields;
            $request ??= $exchange->request('abcdef123456', 10.0);
        });

        $loop->tick();

        self::assertSame(1, $yields, 'The first pause finds the checkpoint waiting.');
        $source = array_first($index->sourceItems());
        $offset = $index->checkpoint($source['id'])['offset'];
        self::assertGreaterThan(0, $offset);
        self::assertLessThan(filesize($this->directory.'/logs/app.log'), $offset);
        self::assertTrue($source['available']);

        $loop->tick();

        self::assertSame(['complete' => true, 'containerId' => 'abcdef123456'], $exchange->result((string) $request));
        self::assertSame($lines, self::collected($index));
    }

    public function testAnArchiveReadInManyShortCyclesIsReadOnce(): void
    {
        $now = gmdate('Y-m-d\TH:i:s\Z');
        $lines = array_map(static fn (int $number): string => sprintf('[%s] app.INFO: line %d %s', $now, $number, hash('sha512', 'line'.$number)), range(1, 2000));
        $archive = gzencode(implode("\n", $lines)."\n");
        file_put_contents($this->directory.'/logs/app.log.1.gz', $archive);
        $index = new LogIndex($this->directory.'/logs.sqlite', memoryRetentionBytes: 67108864);
        $hashed = 0;
        $collector = new Collector($this->configuration(), $index, static function (string $path) use (&$hashed): string {
            ++$hashed;

            return hash_file('xxh128', $path);
        });
        // Each cycle ends at its first pause, so an archive read from its start each time never ends.
        for ($cycles = 0; $cycles < 500 && 'archived' !== (array_first($index->sourceItems())['status'] ?? null); ++$cycles) {
            $collector->tick(pause: static fn (): bool => true);
        }

        self::assertGreaterThan(1, $cycles);
        self::assertSame(1, $hashed);
        self::assertSame($lines, self::collected($index));
        self::assertTrue($index->checkpoint(array_first($index->sourceItems())['id'])['complete']);
    }

    public function testAStoppedLoopWritesTheRecordsItCannotReadAgainToTheDiskStoreAndCollectsNoMore(): void
    {
        $path = $this->directory.'/logs.sqlite';
        $now = gmdate('Y-m-d\TH:i:s\Z');
        file_put_contents($this->directory.'/logs/gone.log', $now." from a deleted file\n");
        file_put_contents($this->directory.'/logs/app.log', $now." from a file\n");
        $index = new LogIndex($path, memoryRetentionBytes: 67108864);
        $index->upsertSource(['id' => 'container', 'name' => 'local:container:abcdef123456', 'kind' => 'container', 'container' => 'abcdef123456', 'status' => 'following', 'available' => true, 'issues' => []]);
        $index->append('container', 'boot', 1, new LogNormalizer()->normalize('from a container', ['timestamp' => gmdate('c')]), ['sequence' => 1]);
        $loop = $this->loop($index, static function (): void {});
        $loop->tick();
        usleep(1010000);
        $loop->tick();
        self::assertCount(3, self::collected($index));
        unlink($this->directory.'/logs/gone.log');
        usleep(1010000);
        $loop->tick();

        $loop->stop(5.0);
        file_put_contents($this->directory.'/logs/app.log', $now." after the stop\n", FILE_APPEND);
        $loop->tick();

        self::assertCount(3, self::collected($index));
        unset($index, $loop);
        self::assertSame([$now.' from a deleted file', 'from a container'], self::collected(new LogIndex($path)), 'The other file is still there to be read again.');
    }

    private function configuration(): AgentConfiguration
    {
        return new AgentConfiguration(['nodeId' => 'local', 'databasePath' => $this->directory.'/logs.sqlite', 'tokenFile' => $this->directory.'/token', 'checkpointTokenFile' => $this->directory.'/checkpoint-token', 'fileRoots' => [['path' => $this->directory.'/logs', 'service' => 'web']]]);
    }

    private function loop(LogIndex $index, \Closure $yield): CollectionLoop
    {
        return new CollectionLoop(new Collector($this->configuration(), $index), new CheckpointExchange($this->directory.'/logs.sqlite'), static fn (\Throwable $error) => throw $error, $yield);
    }

    /** @return list<string> every collected record, in the order of its position in its source */
    private static function collected(LogIndex $index): array
    {
        $lines = [];
        $cursor = null;
        do {
            $page = $index->query(new LogQuery(limit: 500, cursor: $cursor, order: 'asc'));
            array_push($lines, ...array_map(static fn (array $record): string => trim($record['raw']), $page['items']));
            $cursor = $page['nextCursor'];
        } while (null !== $cursor);
        sort($lines, SORT_NATURAL);

        return $lines;
    }
}
