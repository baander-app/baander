<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Shared\Infrastructure\Worker\WorkerChildProcess;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

/** The real supervisor in a process of its own, which takes itself for PID 1. */
final class WorkerSupervisorEndTest extends TestCase
{
    private const string SUPERVISOR = <<<'PHP'
        namespace App\Shared\Infrastructure\Worker {
            function posix_getpid(): int { return 1; }
        }
        namespace {
            require $argv[1] . '/vendor/autoload.php';
            $configuration = new \App\Shared\Application\DTO\WorkerRuntimeConfiguration('worker.baander.app', str_repeat('e', 32), 'control', 0, $argv[2] . '/locks', $argv[3], new \App\Shared\Application\DTO\DeploymentProfile());
            exit((new \App\Shared\Infrastructure\Worker\WorkerSupervisorRunner($argv[1], getenv('DATABASE_URL'), getenv('DATABASE_URL')))->run($configuration));
        }
        PHP;

    private string $directory;

    protected function setUp(): void
    {
        if (!getenv('OUTBOX_TEST_DATABASE_URL')) {
            self::markTestSkipped('Set OUTBOX_TEST_DATABASE_URL to disposable PostgreSQL.');
        }
        $this->directory = sys_get_temp_dir() . '/baander-supervisor-end-' . bin2hex(random_bytes(8));
        mkdir($this->directory . '/ipc', 0700, true);
        file_put_contents($this->directory . '/no-directory', '');
    }

    protected function tearDown(): void
    {
        if (isset($this->directory)) {
            new Filesystem()->remove($this->directory);
        }
    }

    /** @return iterable<string, array{string, list<array{string, string, string}>}> */
    public static function ends(): iterable
    {
        // The database knows no such boot, so it denies the lease.
        yield 'it gets no authority' => ['ipc', [['WARNING', 'worker_supervisor_draining', 'role_failed'], ['ERROR', 'worker_supervisor_stopped', 'role_failed']]];
        yield 'it fails before its loop' => ['no-directory', [['WARNING', 'worker_supervisor_draining', 'supervisor_failed']]];
    }

    /**
     * The first record is there before the children are reaped, so that a drain which passes its limit
     * or is cut short by the operator leaves it behind as well.
     *
     * @param list<array{string, string, string}> $expected
     */
    #[DataProvider('ends')]
    public function testAUnitWritesItsReasonWhenItStartsToEnd(string $ipc, array $expected): void
    {
        $url = (string) getenv('OUTBOX_TEST_DATABASE_URL');
        $output = tmpfile();
        self::assertIsResource($output);
        $project = dirname(__DIR__, 2);
        $child = WorkerChildProcess::start([PHP_BINARY, '-r', self::SUPERVISOR, '--', $project, $this->directory, $this->directory . '/' . $ipc], $project, $output, $output, [
            ...array_filter(getenv(), is_string(...)), 'DATABASE_URL' => $url, 'DATABASE_CONTROL_URL' => $url, 'BAANDER_LOG_DIR' => $this->directory . '/log',
            'REDIS_URL' => 'redis://127.0.0.1:1', 'MESSENGER_TRANSPORT_DSN' => 'redis://127.0.0.1:1/messages',
        ]);
        $deadline = hrtime(true) / 1e9 + 40;
        while ($child->poll(hrtime(true) / 1e9)) {
            if (hrtime(true) / 1e9 >= $deadline) {
                $child->requestStop(hrtime(true) / 1e9, 0);
                self::fail('The supervisor did not end: ' . $this->said($output));
            }
            usleep(10_000);
        }
        self::assertNotSame(0, $child->exitCode());
        self::assertFileExists($this->directory . '/log/error.log', $this->said($output));
        $records = array_map(static function (string $line): array {
            $record = json_decode($line, true, flags: JSON_THROW_ON_ERROR);

            return [$record['level_name'], $record['context']['event'], $record['context']['cause']['reason']];
        }, file($this->directory . '/log/error.log') ?: []);
        self::assertSame($expected, $records, $this->said($output));
        self::assertStringContainsString('"event":"worker_supervisor_draining"', $this->said($output));
    }

    /** @param resource $output */
    private function said($output): string
    {
        return (string) file_get_contents(stream_get_meta_data($output)['uri']);
    }
}
