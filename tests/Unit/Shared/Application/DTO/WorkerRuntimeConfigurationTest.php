<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Application\DTO;

use App\Shared\Application\DTO\DeploymentProfile;
use App\Shared\Application\DTO\WorkerAutoscalingProfile;
use App\Shared\Application\DTO\WorkerRuntimeConfiguration;
use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

final class WorkerRuntimeConfigurationTest extends TestCase
{
    public function testUnitsCarryNoResourceLimitAndAConsoleReservation(): void
    {
        $control = $this->configuration('control');
        self::assertSame('control', $control->unit);
        self::assertSame(0, $control->scheduledConsoleReservationBytes);
        $execution = $this->configuration('execution', 320);
        self::assertSame(320 * 1024 * 1024, $execution->scheduledConsoleReservationBytes);
        self::assertArrayNotHasKey('memoryLimitBytes', get_object_vars($execution));
        self::assertArrayNotHasKey('pidsLimit', get_object_vars($execution));
    }

    public function testChildCeilingFollowsTheProfileSlots(): void
    {
        // Relay, scheduler, the media manager, one media child per slot, and the lease helper; one consumer runs no autoscaler.
        self::assertSame(3 + 20 + 1 + 1, $this->configuration('control', profile: new DeploymentProfile(videoEncoderSlots: 8, audioEncoderSlots: 12))->childProcessCeiling);
        self::assertSame(3 + 4 + 1 + 1, $this->configuration('control')->childProcessCeiling);
        self::assertSame(3 + 2 + 1 + 1, $this->configuration('control', profile: new DeploymentProfile('remux', 2, 4, 1, sharedCopySlots: 2))->childProcessCeiling);
        // Each consumer with one local helper, the scheduled console child, and the lease helper.
        self::assertSame(2 * 2 + 1, $this->configuration('execution')->childProcessCeiling);
        self::assertSame(2 * 2 + 1 + 1, $this->configuration('execution', 320)->childProcessCeiling);
        self::assertSame(5 * 2 + 1 + 1, $this->configuration('execution', 320, autoscaling: new WorkerAutoscalingProfile(maximumConcurrency: 4))->childProcessCeiling);
    }

    public function testTheAutoscalerCountsOnlyWhereTheConsumerCountCanChange(): void
    {
        foreach (['split', 'compact'] as $layout) {
            $profile = new DeploymentProfile(videoEncoderSlots: 3, audioEncoderSlots: 1, workerLayout: $layout);
            $fixed = $this->configuration('control', profile: $profile, autoscaling: new WorkerAutoscalingProfile(2, 2))->childProcessCeiling;
            $scaling = $this->configuration('control', profile: $profile, autoscaling: new WorkerAutoscalingProfile(1, 2))->childProcessCeiling;
            self::assertSame(1, $scaling - $fixed, $layout);
            self::assertSame($fixed, $this->configuration('control', profile: $profile)->childProcessCeiling, $layout);
        }
        self::assertSame(
            $this->configuration('execution', 320, autoscaling: new WorkerAutoscalingProfile(2, 2))->childProcessCeiling,
            $this->configuration('execution', 320, autoscaling: new WorkerAutoscalingProfile(1, 2))->childProcessCeiling,
            'The execution ceiling follows the largest consumer count alone.',
        );
    }

    public function testCompactLayoutLowersBothCeilings(): void
    {
        $split = new DeploymentProfile('remux', 2, 4, 1, sharedCopySlots: 2);
        $compact = new DeploymentProfile('remux', 2, 4, 1, sharedCopySlots: 2, workerLayout: 'compact');
        // One control-loops process replaces the relay, scheduler and media manager.
        self::assertSame(1 + 2 + 1 + 1, $this->configuration('control', profile: $compact)->childProcessCeiling);
        self::assertSame(-2, $this->configuration('control', profile: $compact)->childProcessCeiling - $this->configuration('control', profile: $split)->childProcessCeiling);
        // The scheduled consumer and its helper go; the console child still counts once.
        foreach ([0, 320] as $console) {
            self::assertSame(-2, $this->configuration('execution', $console, profile: $compact)->childProcessCeiling - $this->configuration('execution', $console, profile: $split)->childProcessCeiling);
        }
        self::assertSame(1 * 2 + 1 + 1, $this->configuration('execution', 320, profile: $compact)->childProcessCeiling);
    }

    public function testRemuxRejectsMoreThanOneOrdinaryConsumer(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->configuration('execution', profile: new DeploymentProfile('remux', 2, 4, 1, sharedCopySlots: 2), autoscaling: new WorkerAutoscalingProfile(maximumConcurrency: 2));
    }

    public function testControlCannotReserveScheduledConsole(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->configuration('control', 320);
    }

    #[DataProvider('invalidFields')]
    public function testIdentityReservationAndDirectoryBoundariesAreRejected(string $field, mixed $value): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new WorkerRuntimeConfiguration(...array_replace([
            'namespace' => 'worker.baander.app', 'bootId' => str_repeat('a', 32), 'unit' => 'execution',
            'scheduledConsoleReservationBytes' => 0,
            'lockDirectory' => '/tmp/worker-locks', 'ipcDirectory' => '/run/baander-worker',
            'deploymentProfile' => new DeploymentProfile(videoEncoderSlots: 3, audioEncoderSlots: 1),
        ], [$field => $value]));
    }

    /** @return iterable<string, array{string, mixed}> */
    public static function invalidFields(): iterable
    {
        yield 'unsafe namespace' => ['namespace', 'worker baander.app'];
        yield 'oversized namespace' => ['namespace', str_repeat('a', 129)];
        yield 'short boot' => ['bootId', 'abcd'];
        yield 'uppercase boot' => ['bootId', str_repeat('A', 32)];
        yield 'unknown unit' => ['unit', 'combined'];
        yield 'negative console reservation' => ['scheduledConsoleReservationBytes', -1];
        yield 'insufficient console reservation' => ['scheduledConsoleReservationBytes', 320 * 1024 * 1024 - 1];
        yield 'oversized console reservation' => ['scheduledConsoleReservationBytes', PHP_INT_MAX];
        foreach (['lockDirectory', 'ipcDirectory'] as $field) {
            yield $field . ' relative' => [$field, 'worker-lock'];
            yield $field . ' NUL' => [$field, "/tmp/worker\0lock"];
            yield $field . ' oversized' => [$field, '/' . str_repeat('x', 4096)];
            yield $field . ' traversal' => [$field, '/tmp/../tmp/worker'];
        }
    }

    public function testConsoleReservationAcceptsOnePhpProcessAndTheLargestValue(): void
    {
        self::assertSame(320 * 1024 * 1024, $this->configuration('execution', 320, profile: new DeploymentProfile('remux', 2, 4, 1, sharedCopySlots: 2))->scheduledConsoleReservationBytes);
        self::assertSame(1024 ** 4, $this->configuration('execution', 1048576)->scheduledConsoleReservationBytes);
    }

    private function configuration(string $unit, int $consoleMiB = 0, ?DeploymentProfile $profile = null, WorkerAutoscalingProfile $autoscaling = new WorkerAutoscalingProfile()): WorkerRuntimeConfiguration
    {
        return new WorkerRuntimeConfiguration('worker.baander.app', str_repeat('a', 32), $unit, $consoleMiB * 1024 * 1024,
            '/tmp/worker-locks', '/run/baander-worker', $profile ?? new DeploymentProfile(videoEncoderSlots: 3, audioEncoderSlots: 1), $autoscaling);
    }
}
