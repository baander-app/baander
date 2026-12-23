<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Infrastructure\LogViewer\Agent;

use App\Shared\Infrastructure\LogViewer\Agent\AgentConfiguration;
use App\Shared\Infrastructure\LogViewer\Agent\CheckpointExchange;
use App\Shared\Infrastructure\LogViewer\Agent\CollectionLoop;
use App\Shared\Infrastructure\LogViewer\Agent\Collector;
use App\Shared\Infrastructure\LogViewer\LogIndex;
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
                });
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
        });
        $loop->tick();
        $loop->tick();
        self::assertSame([LogStorageLimitException::class], $failures, 'The next cycle is due a second later.');
        usleep(1010000);
        $loop->tick();
        self::assertSame([LogStorageLimitException::class, LogStorageLimitException::class], $failures);
    }
}
