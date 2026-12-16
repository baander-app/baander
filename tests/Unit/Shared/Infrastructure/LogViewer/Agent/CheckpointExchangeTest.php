<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Infrastructure\LogViewer\Agent;

use App\Shared\Infrastructure\LogViewer\Agent\AgentConfiguration;
use App\Shared\Infrastructure\LogViewer\Agent\CheckpointExchange;
use App\Shared\Infrastructure\LogViewer\Agent\Collector;
use App\Shared\Infrastructure\LogViewer\LogIndex;
use App\Tests\Fixtures\Swoole\CoroutineProbe;
use PHPUnit\Framework\TestCase;

final class CheckpointExchangeTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/baander-checkpoint-exchange-'.(random_bytes(8) |> bin2hex(...));
        mkdir($this->directory, 0700);
    }

    protected function tearDown(): void
    {
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->directory, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($this->directory);
    }

    public function testAReaderPollingWhileTheAnswerIsWrittenNeverReadsItPartlyWritten(): void
    {
        // The agent's checkpoint handler polls for the answer from one coroutine while the
        // collection timer writes it from another, with the file hook on. The child process keeps
        // the hook out of this one.
        $script = <<<'PHP'
            require $argv[1];
            [, , $directory, $iterations] = $argv;
            $config = new App\Shared\Infrastructure\LogViewer\Agent\AgentConfiguration(['nodeId' => 'local', 'databasePath' => $directory.'/logs.sqlite', 'tokenFile' => $directory.'/token', 'checkpointTokenFile' => $directory.'/checkpoint-token', 'fileRoots' => []]);
            $pacer = $directory.'/pacer';
            file_put_contents($pacer, '.');
            Swoole\Runtime::enableCoroutine(SWOOLE_HOOK_FILE);
            $answered = 0;
            $unreadable = 0;
            Swoole\Coroutine\run(static function () use ($config, $directory, $iterations, $pacer, &$answered, &$unreadable): void {
                $exchange = new App\Shared\Infrastructure\LogViewer\Agent\CheckpointExchange($directory.'/logs.sqlite');
                $collector = new App\Shared\Infrastructure\LogViewer\Agent\Collector($config, new App\Shared\Infrastructure\LogViewer\LogIndex($directory.'/logs.sqlite'));
                for ($iteration = 0; $iteration < (int) $iterations; ++$iteration) {
                    $id = $exchange->request('abcdef123456', 5.0);
                    $read = new Swoole\Coroutine\Channel(1);
                    Swoole\Coroutine::create(static function () use ($exchange, $id, $pacer, $read, &$answered, &$unreadable): void {
                        for ($answer = null; null === $answer;) {
                            try {
                                $answer = $exchange->result($id);
                            } catch (JsonException) {
                                ++$unreadable;
                            }
                            // A stat does not suspend under the file hook and a read does, so the
                            // writer runs between two polls.
                            file_get_contents($pacer);
                        }
                        ++$answered;
                        $read->push(true);
                    });
                    $exchange->process($collector);
                    $read->pop(5);
                }
            });
            echo json_encode(['answered' => $answered, 'unreadable' => $unreadable], JSON_THROW_ON_ERROR);
            PHP;
        $process = CoroutineProbe::create(['-r', $script, dirname(__DIR__, 6).'/vendor/autoload.php', $this->directory, '200']);
        $process->setTimeout(60);
        $process->run();

        $output = $process->getOutput();
        self::assertTrue($process->isSuccessful(), $output.$process->getErrorOutput());
        self::assertSame(['answered' => 200, 'unreadable' => 0], json_decode($output, true, flags: JSON_THROW_ON_ERROR));
    }

    public function testTheAnswerIsLeftWholeWithoutATemporaryFile(): void
    {
        $exchange = new CheckpointExchange($this->directory.'/logs.sqlite');
        $id = $exchange->request('abcdef123456', 5.0);

        $exchange->process($this->collector());

        self::assertSame([$id.'.response'], $this->spool());
        $answer = (string) file_get_contents($this->directory.'/logs.sqlite.checkpoints/'.$id.'.response');
        self::assertSame(['complete' => true, 'containerId' => 'abcdef123456'], json_decode($answer, true, flags: JSON_THROW_ON_ERROR));
    }

    public function testAnExpiredRequestGetsNoAnswerAndOnlyAnswersOlderThanAMinuteAreSwept(): void
    {
        $exchange = new CheckpointExchange($this->directory.'/logs.sqlite');
        $exchange->request('abcdef123456', 0.1);
        $stale = $this->directory.'/logs.sqlite.checkpoints/'.str_repeat('a', 32).'.response';
        file_put_contents($stale, '{"complete":true}');
        touch($stale, time() - 61);
        $fresh = str_repeat('b', 32).'.response';
        file_put_contents($this->directory.'/logs.sqlite.checkpoints/'.$fresh, '{"complete":true}');
        usleep(150000);

        $exchange->process($this->collector());

        self::assertSame([$fresh], $this->spool());
    }

    public function testARequestThatCannotBeDecodedIsRemovedAndTheNextIsAnswered(): void
    {
        $exchange = new CheckpointExchange($this->directory.'/logs.sqlite');
        $id = $exchange->request('abcdef123456', 5.0);
        // Spool order is by name, so the empty request is processed first.
        touch($this->directory.'/logs.sqlite.checkpoints/'.str_repeat('0', 32).'.request');

        $exchange->process($this->collector());

        self::assertSame([$id.'.response'], $this->spool());
        self::assertSame(['complete' => true, 'containerId' => 'abcdef123456'], $exchange->result($id));
    }

    public function testAnAnswerPublishedDuringTheLastSleepIsReturned(): void
    {
        $exchange = new CheckpointExchange($this->directory.'/logs.sqlite');
        $id = $exchange->request('abcdef123456', 5.0);
        $collector = $this->collector();
        $now = 100.0;
        $sleeps = 0;

        // The request's own expiry, five seconds of real time, has not passed when the collection
        // runs; only the wait's clock moves past its deadline.
        $answer = $exchange->awaitAnswer($id, 0.2, static function () use ($exchange, $collector, &$now, &$sleeps): void {
            ++$sleeps;
            $exchange->process($collector);
            $now = 101.0;
        }, static function () use (&$now): float {
            return $now;
        });

        self::assertSame(['complete' => true, 'containerId' => 'abcdef123456'], $answer);
        self::assertSame(1, $sleeps);
    }

    public function testAnAnswerPublishedBeforeTheFirstCheckIsReturnedWithoutASleep(): void
    {
        $exchange = new CheckpointExchange($this->directory.'/logs.sqlite');
        $id = $exchange->request('abcdef123456', 5.0);
        $exchange->process($this->collector());
        $sleeps = 0;

        $answer = $exchange->awaitAnswer($id, 0.2, static function () use (&$sleeps): void {
            ++$sleeps;
        }, static fn (): float => 100.0);

        self::assertSame(['complete' => true, 'containerId' => 'abcdef123456'], $answer);
        self::assertSame(0, $sleeps);
    }

    public function testNoAnswerByTheDeadlineReturnsTheDeadlineAnswerOnceTheWaitHasSleptPastIt(): void
    {
        $exchange = new CheckpointExchange($this->directory.'/logs.sqlite');
        $id = $exchange->request('abcdef123456', 5.0);
        $now = 100.0;

        $answer = $exchange->awaitAnswer($id, 0.2, static function (float $seconds) use (&$now): void {
            $now += $seconds;
        }, static function () use (&$now): float {
            return $now;
        });

        self::assertSame(['complete' => false, 'error' => 'Final collection deadline expired; history may contain a gap.'], $answer);
        self::assertGreaterThanOrEqual(100.0 + 0.2, $now);
    }

    public function testAnAnswerIsRemovedOnceRead(): void
    {
        $exchange = new CheckpointExchange($this->directory.'/logs.sqlite');
        $id = $exchange->request('abcdef123456', 5.0);
        $exchange->process($this->collector());

        $exchange->awaitAnswer($id, 0.2, static function (): void {}, static fn (): float => 100.0);

        self::assertSame([], $this->spool());
    }

    private function collector(): Collector
    {
        $config = new AgentConfiguration(['nodeId' => 'local', 'databasePath' => $this->directory.'/logs.sqlite', 'tokenFile' => $this->directory.'/token', 'checkpointTokenFile' => $this->directory.'/checkpoint-token', 'fileRoots' => []]);

        return new Collector($config, new LogIndex($this->directory.'/logs.sqlite'));
    }

    /** @return list<string> */
    private function spool(): array
    {
        return array_diff(scandir($this->directory.'/logs.sqlite.checkpoints') ?: [], ['.', '..']) |> array_values(...);
    }
}
