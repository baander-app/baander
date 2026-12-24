<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Infrastructure\LogViewer\Agent;

use App\Shared\Application\LogViewer\LogQuery;
use App\Shared\Infrastructure\LogViewer\Agent\AgentConfiguration;
use App\Shared\Infrastructure\LogViewer\Agent\Collector;
use App\Shared\Infrastructure\LogViewer\LogIndex;
use App\Shared\Infrastructure\LogViewer\LogNormalizer;
use PHPUnit\Framework\TestCase;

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
