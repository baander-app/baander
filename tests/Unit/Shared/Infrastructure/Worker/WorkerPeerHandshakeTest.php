<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Infrastructure\Worker;

use App\Shared\Application\DTO\DeploymentProfile;
use App\Shared\Infrastructure\Worker\WorkerChildProcess;
use App\Shared\Infrastructure\Worker\WorkerPeerHandshake;
use PHPUnit\Framework\TestCase;

final class WorkerPeerHandshakeTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/baander-peer-' . bin2hex(random_bytes(8));
    }

    protected function tearDown(): void
    {
        $boot = $this->directory . '/' . str_repeat('a', 32);
        foreach (glob($boot . '/*') ?: [] as $file) {
            unlink($file);
        }
        if (is_dir($boot)) { rmdir($boot); }
        if (is_dir($this->directory)) { rmdir($this->directory); }
    }

    public function testConcurrentUnitsAcceptTheSameNewPrivateBootDirectory(): void
    {
        self::assertTrue(mkdir($this->directory, 0700));
        $code = <<<'PHP'
namespace App\Shared\Infrastructure\Worker;
function mkdir(string $path, int $mode, bool $recursive): bool
{
    $barrier = $GLOBALS['argv'][2];
    file_put_contents($barrier . '/arrived-' . $GLOBALS['argv'][3], 'ready');
    $deadline = hrtime(true) / 1e9 + 3;
    while (!is_file($barrier . '/arrived-control') || !is_file($barrier . '/arrived-execution')) {
        if (hrtime(true) / 1e9 >= $deadline) { throw new \RuntimeException('Concurrent directory barrier timed out.'); }
        clearstatcache();
        usleep(1000);
    }
    return \mkdir($path, $mode, $recursive);
}
require $argv[1] . '/vendor/autoload.php';
try {
    new WorkerPeerHandshake($argv[2], 'worker.baander.app', str_repeat('a', 32), $argv[3], hrtime(true) / 1e9, new \App\Shared\Application\DTO\DeploymentProfile());
    exit(0);
} catch (\Throwable $error) {
    fwrite(STDERR, $error->getMessage());
    exit(1);
}
PHP;
        $output = tmpfile();
        self::assertIsResource($output);
        $children = [];
        try {
            foreach (['control', 'execution'] as $unit) {
                $children[] = WorkerChildProcess::start([PHP_BINARY, '-r', $code, '--', dirname(__DIR__, 5), $this->directory, $unit], dirname(__DIR__, 5), $output, $output);
            }
            $deadline = hrtime(true) / 1e9 + 5;
            foreach ($children as $child) {
                while ($child->poll(hrtime(true) / 1e9)) {
                    if (hrtime(true) / 1e9 >= $deadline) {
                        self::fail('Concurrent boot directory creation did not finish.');
                    }
                    usleep(1000);
                }
                self::assertSame(0, $child->exitCode(), 'Both units must accept the directory created concurrently by their peer.');
            }
            self::assertSame(0700, fileperms($this->directory . '/' . str_repeat('a', 32)) & 0777);
        } finally {
            unset($child, $children);
            fclose($output);
            foreach (['control', 'execution'] as $unit) {
                $marker = $this->directory . '/arrived-' . $unit;
                if (is_file($marker)) { unlink($marker); }
            }
        }
    }

    public function testExistingDirectoryPermissionsAreRejectedWithoutChangingThem(): void
    {
        $boot = $this->directory . '/' . str_repeat('a', 32);
        self::assertTrue(mkdir($boot, 0755, true));
        try {
            $this->peer('control');
            self::fail('An existing directory accessible to other users cannot authorize worker IPC.');
        } catch (\RuntimeException) {
            self::assertSame(0755, fileperms($boot) & 0777);
        }
    }

    public function testPeerRequiresMatchingEpochAndLiveHeartbeat(): void
    {
        $control = $this->peer('control');
        $execution = $this->peer('execution');
        self::assertFalse($control->ready(4, 10));
        $execution->publish(4, true, false, 10);
        self::assertTrue($control->ready(4, 10.1));
        $this->expectExceptionMessage('Worker peer heartbeat lost.');
        $control->ready(4, 30);
    }

    /**
     * A pause of the host or its disk delays every heartbeat. An old one admits nothing, and only
     * one that is older than the lease allows for ends the pair.
     */
    public function testAPeerThatStoodStillIsWaitedForWhileTheLeaseCanLast(): void
    {
        $control = $this->peer('control');
        $execution = $this->peer('execution');
        $execution->publish(4, true, false, 10);
        self::assertTrue($control->ready(4, 13));
        self::assertTrue($control->ready(4, 15.9));
        self::assertFalse($control->ready(4, 16));
        self::assertFalse($control->ready(4, 29.9));
        $execution->publish(4, true, false, 29.95);
        self::assertTrue($control->ready(4, 30));
    }

    public function testHeartbeatPublishedWhileTheObserverStalledIsFresh(): void
    {
        $clock = 10.0;
        $control = new WorkerPeerHandshake($this->directory, 'worker.baander.app', str_repeat('a', 32), 'control', 10,
            new DeploymentProfile(), static function () use (&$clock): float {
                return $clock;
            });
        $execution = $this->peer('execution');
        // Control read its clock at 10.0 and stalled; execution published at 10.6 meanwhile.
        $execution->publish(4, true, false, 10.6);
        $clock = 10.7;
        self::assertTrue($control->ready(4, 10.0));
        // A heartbeat ahead of the later reading is still rejected; the same state republishes
        // only after the heartbeat interval, so this one is a cadence write.
        $execution->publish(4, true, false, 11.6);
        $this->expectException(\RuntimeException::class);
        $control->ready(4, 10.0);
    }

    public function testHeartbeatCadenceGatesSameStateWhileChangesLandImmediately(): void
    {
        $execution = $this->peer('execution');
        $path = $this->directory . '/' . str_repeat('a', 32) . '/execution.json';
        $execution->publish(4, true, false, 10);
        $first = file_get_contents($path);
        // Same state inside the heartbeat interval: the file keeps the first write's timestamp.
        $execution->publish(4, true, false, 10.5);
        self::assertSame($first, file_get_contents($path));
        // A state change lands within the interval, not on the cadence.
        $execution->publish(4, true, true, 10.6);
        $changed = json_decode(file_get_contents($path), true);
        self::assertSame(10.6, $changed['time']);
        self::assertTrue($changed['draining']);
        // The cadence write refreshes liveness without a state change.
        $execution->publish(4, true, true, 11.6);
        self::assertSame(11.6, json_decode(file_get_contents($path), true)['time']);
    }

    public function testStaleObservationWithoutAClockRejectsAFresherHeartbeat(): void
    {
        $control = $this->peer('control');
        $this->peer('execution')->publish(4, true, false, 10.6);
        $this->expectException(\RuntimeException::class);
        $control->ready(4, 10.0);
    }

    public function testMismatchingDeploymentProfileCannotAdmitBusiness(): void
    {
        $control = $this->peer('control');
        $execution = new WorkerPeerHandshake($this->directory, 'worker.baander.app', str_repeat('a', 32), 'execution', 10,
            new DeploymentProfile('remux', 2, 4, 1, sharedCopySlots: 2));
        $execution->publish(4, true, false, 10);
        $this->expectException(\RuntimeException::class);
        $control->ready(4, 10);
    }

    public function testMismatchingEpochCannotAdmitBusiness(): void
    {
        $control = $this->peer('control');
        $this->peer('execution')->publish(5, true, false, 10);
        $this->expectException(\RuntimeException::class);
        $control->ready(4, 10);
    }

    public function testPeerDrainingStopsAdmissionImmediately(): void
    {
        $control = $this->peer('control');
        $execution = $this->peer('execution');
        $execution->publish(4, true, false, 10);
        self::assertTrue($control->ready(4, 10));
        $execution->publish(4, false, true, 10.1);
        $this->expectExceptionMessage('Worker peer is draining.');
        $control->ready(4, 10.1);
    }

    public function testMissingPeerFailsAtStartupDeadline(): void
    {
        $control = $this->peer('control');
        self::assertFalse($control->ready(null, 10 + WorkerPeerHandshake::STARTUP_SECONDS - 0.1));
        $this->expectException(\RuntimeException::class);
        $control->ready(null, 10 + WorkerPeerHandshake::STARTUP_SECONDS);
    }

    public function testMalformedHeartbeatFailsClosed(): void
    {
        $control = $this->peer('control');
        file_put_contents($this->directory . '/' . str_repeat('a', 32) . '/execution.json', '{}');
        chmod($this->directory . '/' . str_repeat('a', 32) . '/execution.json', 0600);
        $this->expectException(\RuntimeException::class);
        $control->ready(null, 10);
    }

    private function peer(string $unit): WorkerPeerHandshake
    {
        return new WorkerPeerHandshake($this->directory, 'worker.baander.app', str_repeat('a', 32), $unit, 10, new DeploymentProfile());
    }
}
