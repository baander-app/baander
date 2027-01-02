<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Infrastructure\Worker;

use App\Shared\Application\DTO\DeploymentProfile;
use App\Shared\Application\DTO\WorkerAutoscalingProfile;
use App\Shared\Infrastructure\Worker\DeploymentOperatorManifest;
use App\Shared\Infrastructure\Worker\DeploymentReadiness;
use App\Shared\Infrastructure\Worker\DoctrineDeploymentInventory;
use App\Shared\Infrastructure\Worker\DoctrineDeploymentLease;
use App\Shared\Infrastructure\Worker\WorkerPeerHandshake;
use App\Shared\Infrastructure\Worker\WorkerReadinessObservation;
use App\Shared\Infrastructure\Worker\WorkerReadinessRecord;
use Baander\Core\WorkerReadinessFile;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/** The operator's readiness reads each supervisor's record with `docker cp` and starts nothing in a unit. */
final class DeploymentReadinessTest extends TestCase
{
    private const int EPOCH = 3;
    private const array CONTAINERS = ['control' => 'control-container', 'execution' => 'execution-container'];

    private string $directory;
    private float $now = 100.0;
    /** @var list<list<string>> */
    private array $calls = [];
    /** @var array<string,list<string|(\Closure(): string)|\Throwable>> Each unit's successive reads; the last repeats. */
    private array $reads = [];

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/baander-readiness-' . bin2hex(random_bytes(8));
        self::assertTrue(mkdir($this->directory . '/' . str_repeat('a', 32), 0700, true));
    }

    protected function tearDown(): void
    {
        foreach (glob($this->directory . '/' . str_repeat('a', 32) . '/*') ?: [] as $path) {
            unlink($path);
        }
        rmdir($this->directory . '/' . str_repeat('a', 32));
        rmdir($this->directory);
    }

    /** @return iterable<string,array{WorkerAutoscalingProfile,DeploymentProfile}> */
    public static function layouts(): iterable
    {
        yield 'split at a fixed count' => [new WorkerAutoscalingProfile(), new DeploymentProfile()];
        yield 'split that scales' => [new WorkerAutoscalingProfile(maximumConcurrency: 2), new DeploymentProfile()];
        yield 'compact at a fixed count' => [new WorkerAutoscalingProfile(), new DeploymentProfile(workerLayout: 'compact')];
        yield 'compact that scales' => [new WorkerAutoscalingProfile(maximumConcurrency: 2), new DeploymentProfile(workerLayout: 'compact')];
    }

    #[DataProvider('layouts')]
    public function testTwoFreshMatchingRecordsConfirmReadinessThroughDockerCpAlone(WorkerAutoscalingProfile $autoscaling, DeploymentProfile $deployment): void
    {
        $manifest = self::manifest($autoscaling, $deployment);
        foreach (['control', 'execution'] as $unit) {
            $this->reads[$unit] = [$this->published($unit, $manifest)];
        }
        $this->confirm($manifest);
        self::assertCount(2, $this->calls);
        foreach ($this->calls as $index => $arguments) {
            $unit = $index === 0 ? 'control' : 'execution';
            self::assertSame(['container', 'cp', self::CONTAINERS[$unit] . ':/run/baander-worker/' . str_repeat('a', 32) . '/' . $unit . '-readiness.json', '-'], $arguments);
            self::assertNotContains('exec', $arguments);
        }
    }

    /** `docker container cp` reads size and content apart, so a record may only be replaced by one of its own length. */
    public function testRecordsOfAnyContentHaveOneLength(): void
    {
        $manifest = self::manifest();
        $records = [
            $this->recordJson('control', $manifest),
            $this->recordJson('execution', $manifest, time: 123456.789012345),
            $this->recordJson('control', $manifest, workers: [], cause: ['reason' => 'awaiting_observation']),
        ];

        self::assertSame(
            [WorkerReadinessFile::MAX_BYTES, WorkerReadinessFile::MAX_BYTES, WorkerReadinessFile::MAX_BYTES],
            array_map(strlen(...), $records),
        );
    }

    /** @return iterable<string,array{\Closure(DeploymentReadinessTest, DeploymentOperatorManifest): string, string}> */
    public static function rejectedRecords(): iterable
    {
        yield 'stale' => [static fn (self $test, DeploymentOperatorManifest $manifest): string => $test->published('control', $manifest, time: 100.0 - WorkerReadinessRecord::STALE_AFTER_SECONDS), 'stale'];
        yield 'dated ahead of the reader' => [static fn (self $test, DeploymentOperatorManifest $manifest): string => $test->published('control', $manifest, time: 100.0 + WorkerPeerHandshake::FUTURE_TOLERANCE_SECONDS + 0.05), 'dated ahead'];
        yield 'foreign namespace' => [static fn (self $test, DeploymentOperatorManifest $manifest): string => $test->published('control', $manifest, namespace: 'foreign.baander.app'), 'another unit'];
        yield 'foreign boot' => [static fn (self $test, DeploymentOperatorManifest $manifest): string => $test->published('control', $manifest, bootId: str_repeat('b', 32)), 'another unit'];
        yield 'foreign unit' => [static fn (self $test, DeploymentOperatorManifest $manifest): string => self::archive('control', $test->recordJson('execution', $manifest)), 'another unit'];
        yield 'another lease epoch' => [static fn (self $test, DeploymentOperatorManifest $manifest): string => $test->published('control', $manifest, epoch: self::EPOCH + 1), 'another lease epoch'];
        yield 'another autoscaling profile' => [static fn (self $test, DeploymentOperatorManifest $manifest): string => $test->published('control', $manifest, autoscaling: new WorkerAutoscalingProfile(maximumConcurrency: 2)), 'other profiles'];
        yield 'another deployment profile' => [static fn (self $test, DeploymentOperatorManifest $manifest): string => $test->published('control', $manifest, deployment: new DeploymentProfile(webWorkers: 8)), 'other profiles'];
        yield 'split workers missing one' => [static fn (self $test, DeploymentOperatorManifest $manifest): string => $test->published('control', $manifest, workers: ['relay' => 1, 'scheduler' => 1]), 'differs from the unit layout'];
        yield 'compact workers in a split unit' => [static fn (self $test, DeploymentOperatorManifest $manifest): string => $test->published('control', $manifest, workers: ['control-loops' => 1]), 'differs from the unit layout'];
        yield 'an autoscaler at a fixed count' => [static fn (self $test, DeploymentOperatorManifest $manifest): string => $test->published('control', $manifest, workers: ['relay' => 1, 'scheduler' => 1, 'media' => 1, 'autoscaler' => 1]), 'differs from the unit layout'];
        yield 'oversized record' => [static fn (self $test, DeploymentOperatorManifest $manifest): string => self::archive('control', str_pad($test->recordJson('control', $manifest), WorkerReadinessFile::MAX_BYTES + 1)), 'oversized'];
        yield 'record open to other users' => [static fn (self $test, DeploymentOperatorManifest $manifest): string => self::archive('control', $test->recordJson('control', $manifest), mode: 0644), 'open to other users'];
        yield 'another file' => [static fn (self $test, DeploymentOperatorManifest $manifest): string => self::archive('execution', $test->recordJson('control', $manifest)), 'regular file'];
        yield 'a second file' => [static fn (self $test, DeploymentOperatorManifest $manifest): string => substr(self::archive('control', rtrim($test->recordJson('control', $manifest))), 0, -1024) . self::archive('control', '{}'), 'more than the record'];
        yield 'time as a string' => [static fn (self $test, DeploymentOperatorManifest $manifest): string => $test->edited($manifest, static fn (array $record): array => [...$record, 'time' => '100.0']), 'malformed'];
        yield 'ready as 1' => [static fn (self $test, DeploymentOperatorManifest $manifest): string => $test->edited($manifest, static fn (array $record): array => [...$record, 'ready' => 1]), 'malformed'];
        yield 'workers as a string' => [static fn (self $test, DeploymentOperatorManifest $manifest): string => $test->edited($manifest, static fn (array $record): array => [...$record, 'workers' => 'relay']), 'malformed'];
        yield 'an extra field' => [static fn (self $test, DeploymentOperatorManifest $manifest): string => $test->edited($manifest, static fn (array $record): array => [...$record, 'host' => 'control']), 'another unit'];
        yield 'a missing field' => [static fn (self $test, DeploymentOperatorManifest $manifest): string => $test->edited($manifest, static fn (array $record): array => array_diff_key($record, ['cause' => null])), 'another unit'];
        yield 'a reordered field' => [static fn (self $test, DeploymentOperatorManifest $manifest): string => $test->edited($manifest, static fn (array $record): array => ['bootId' => $record['bootId'], ...$record]), 'another unit'];
        yield 'a not-ready record with workers' => [static fn (self $test, DeploymentOperatorManifest $manifest): string => $test->edited($manifest, static fn (array $record): array => [...$record, 'ready' => false, 'cause' => ['reason' => 'awaiting_observation']]), 'malformed'];
        yield 'a not-ready record without a cause' => [static fn (self $test, DeploymentOperatorManifest $manifest): string => $test->edited($manifest, static fn (array $record): array => [...$record, 'workers' => [], 'ready' => false]), 'malformed'];
        yield 'a not-ready record whose cause is not text' => [static fn (self $test, DeploymentOperatorManifest $manifest): string => $test->edited($manifest, static fn (array $record): array => [...$record, 'workers' => [], 'ready' => false, 'cause' => ['reason' => 1]]), 'malformed'];
        yield 'a ready record with a cause' => [static fn (self $test, DeploymentOperatorManifest $manifest): string => $test->edited($manifest, static fn (array $record): array => [...$record, 'cause' => ['reason' => 'awaiting_observation']]), 'differs from the unit layout'];
        yield 'a generation of 0' => [static fn (self $test, DeploymentOperatorManifest $manifest): string => $test->edited($manifest, static fn (array $record): array => array_replace_recursive($record, ['workers' => ['relay' => 0]])), 'differs from the unit layout'];
        yield 'a generation of "1"' => [static fn (self $test, DeploymentOperatorManifest $manifest): string => $test->edited($manifest, static fn (array $record): array => array_replace_recursive($record, ['workers' => ['relay' => '1']])), 'differs from the unit layout'];
    }

    /** @param \Closure(DeploymentReadinessTest, DeploymentOperatorManifest): string $archive */
    #[DataProvider('rejectedRecords')]
    public function testRecordsOutsideTheAdmittedPairAreRejected(\Closure $archive, string $message): void
    {
        $manifest = self::manifest();
        $this->reads = ['control' => [$archive($this, $manifest)], 'execution' => [$this->published('execution', $manifest)]];
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage($message);
        $this->confirm($manifest);
    }

    public function testAMissingRecordIsRejected(): void
    {
        $manifest = self::manifest();
        // DockerWorkerCommand reports a `docker cp` of a missing path as a failed command.
        $this->reads = ['control' => [new RuntimeException('Docker containment command failed; no retirement is confirmed.')], 'execution' => [$this->published('execution', $manifest)]];
        $this->expectExceptionMessage('Docker containment command failed');
        $this->confirm($manifest);
    }

    /** The reading the freshness bound uses comes after the read, so a stall in between dates nothing ahead. */
    public function testARecordPublishedWhileTheReadStalledIsFresh(): void
    {
        $manifest = self::manifest();
        $this->reads = ['control' => [$this->stalledRead($this->published('control', $manifest, time: 100.9))],
            'execution' => [$this->published('execution', $manifest, time: 101.0)]];
        $this->confirm($manifest);
        $this->now = 100.0;
        $this->reads = ['control' => [$this->stalledRead($this->published('control', $manifest, time: 101.0 + WorkerPeerHandshake::FUTURE_TOLERANCE_SECONDS + 0.05))],
            'execution' => [$this->published('execution', $manifest, time: 101.0)]];
        $this->expectExceptionMessage('dated ahead');
        $this->confirm($manifest);
    }

    public function testARecordThatTurnsReadyInsideTheSettleWindowConfirmsReadiness(): void
    {
        $manifest = self::manifest();
        $this->reads = ['control' => [$this->published('control', $manifest, workers: [], cause: ['reason' => 'awaiting_observation']), $this->published('control', $manifest)],
            'execution' => [$this->published('execution', $manifest)]];
        $this->confirm($manifest, settleSeconds: 2.0);
        self::assertSame(['control', 'execution', 'control'], array_map(static fn (array $arguments): string => str_starts_with($arguments[2], 'control') ? 'control' : 'execution', $this->calls));
    }

    public function testARecordThatStaysNotReadyFailsOnceTheSettleWindowCloses(): void
    {
        $manifest = self::manifest();
        $this->reads = ['control' => [$this->published('control', $manifest)],
            'execution' => [$this->published('execution', $manifest, workers: [], cause: ['reason' => 'observation_failed', 'error' => 'RedisException', 'source' => 'WorkerReadinessObservation.php:120'])]];
        $this->expectExceptionMessage('did not turn ready');
        try {
            $this->confirm($manifest, settleSeconds: 0.0);
        } finally {
            self::assertCount(2, $this->calls);
        }
    }

    /**
     * A record the supervisor's writer publishes for this boot, wrapped as `docker cp` streams it.
     *
     * @param array<string,int>|null $workers The layout's workers at generation 1 unless given.
     * @param array<string,string>|null $cause
     */
    public function published(string $unit, DeploymentOperatorManifest $manifest, ?float $time = null, ?string $namespace = null, ?string $bootId = null,
        int $epoch = self::EPOCH, ?WorkerAutoscalingProfile $autoscaling = null, ?DeploymentProfile $deployment = null, ?array $workers = null, ?array $cause = null): string
    {
        return self::archive($unit, $this->recordJson($unit, $manifest, $time, $namespace, $bootId, $epoch, $autoscaling, $deployment, $workers, $cause));
    }

    /**
     * @param array<string,int>|null $workers
     * @param array<string,string>|null $cause
     */
    public function recordJson(string $unit, DeploymentOperatorManifest $manifest, ?float $time = null, ?string $namespace = null, ?string $bootId = null,
        int $epoch = self::EPOCH, ?WorkerAutoscalingProfile $autoscaling = null, ?DeploymentProfile $deployment = null, ?array $workers = null, ?array $cause = null): string
    {
        $bootId ??= $manifest->bootId;
        if (!is_dir($this->directory . '/' . $bootId)) {
            self::assertTrue(mkdir($this->directory . '/' . $bootId, 0700));
        }
        $workers ??= array_map(static fn (): int => 1, WorkerReadinessObservation::layout($unit, $manifest->autoscaling, $manifest->deploymentProfile));
        (new WorkerReadinessRecord($this->directory, $namespace ?? $manifest->namespace, $bootId, $unit, $autoscaling ?? $manifest->autoscaling, $deployment ?? $manifest->deploymentProfile))
            ->publish($epoch, $workers, $cause, $time ?? $this->now);
        $path = WorkerReadinessFile::path($this->directory, $bootId, $unit);
        $json = file_get_contents($path);
        self::assertIsString($json);
        unlink($path);
        if ($bootId !== $manifest->bootId) {
            rmdir($this->directory . '/' . $bootId);
        }
        return $json;
    }

    /**
     * The control unit's ready record for this boot with its decoded fields changed, encoded again
     * as a writer that skipped the record's own checks would.
     *
     * @param \Closure(array<string,mixed>): array<string,mixed> $edit
     */
    public function edited(DeploymentOperatorManifest $manifest, \Closure $edit): string
    {
        $record = json_decode($this->recordJson('control', $manifest), true, flags: JSON_THROW_ON_ERROR);
        $json = json_encode($edit($record), JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
        return self::archive('control', $json);
    }

    /** A tar stream as `docker cp` writes one file: a ustar header, the padded content and two zero blocks. */
    private static function archive(string $unit, string $content, int $mode = 0600): string
    {
        $header = str_pad($unit . '-readiness.json', 100, "\0") . sprintf("%07o\0%07o\0%07o\0%011o\0%011o\0", $mode, 33, 33, strlen($content), 1_796_000_000)
            . '        ' . '0' . str_repeat("\0", 100) . "ustar\0" . '00' . str_repeat("\0", 247);
        $bytes = unpack('C*', $header);
        self::assertIsArray($bytes);
        $checksum = array_sum($bytes);
        $header = substr_replace($header, sprintf("%06o\0 ", $checksum), 148, 8);
        $blocks = intdiv(strlen($content) + 511, 512);
        return $header . str_pad($content, 512 * $blocks, "\0") . str_repeat("\0", 1024);
    }

    /** The read returns once the clock has moved a second past the reader's earlier reading. */
    private function stalledRead(string $archive): \Closure
    {
        return function () use ($archive): string {
            $this->now += 1.0;
            return $archive;
        };
    }

    private function confirm(DeploymentOperatorManifest $manifest, float $settleSeconds = DeploymentReadiness::SETTLE_SECONDS): void
    {
        $execute = function (array $arguments): string {
            $this->calls[] = $arguments;
            $unit = str_starts_with($arguments[2] ?? '', 'control') ? 'control' : 'execution';
            $read = count($this->reads[$unit]) > 1 ? array_shift($this->reads[$unit]) : $this->reads[$unit][0];
            if ($read instanceof \Throwable) {
                throw $read;
            }
            return $read instanceof \Closure ? $read() : $read;
        };
        $connection = $this->createStub(Connection::class);
        $readiness = new DeploymentReadiness(new DoctrineDeploymentInventory($connection), new DoctrineDeploymentLease($connection), $execute, fn (): float => $this->now, $settleSeconds);
        (new \ReflectionMethod($readiness, 'confirmRecords'))->invoke($readiness, $manifest, self::EPOCH, self::CONTAINERS, $execute);
    }

    private static function manifest(WorkerAutoscalingProfile $autoscaling = new WorkerAutoscalingProfile(), DeploymentProfile $deployment = new DeploymentProfile()): DeploymentOperatorManifest
    {
        $fields = array_replace(DeploymentPairManifestTest::fields(), ['dockerBinary' => '/bin/true',
            'autoscaling' => json_decode($autoscaling->toJson(), true, flags: JSON_THROW_ON_ERROR),
            'deploymentProfile' => json_decode($deployment->toJson(), true, flags: JSON_THROW_ON_ERROR)]);
        return DeploymentOperatorManifest::fromJson(json_encode($fields, JSON_THROW_ON_ERROR), '/var/www/html');
    }
}
