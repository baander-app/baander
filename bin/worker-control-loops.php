#!/usr/bin/env php
<?php

declare(strict_types=1);

use App\Kernel;
use App\Scheduler\Infrastructure\Process\SchedulerWorkerRunner;
use App\Shared\Application\DTO\DeploymentProfile;
use App\Shared\Infrastructure\Event\OutboxRelayLoop;
use App\Shared\Infrastructure\Worker\BootstrapMemory;
use App\Shared\Infrastructure\Worker\CooperativeLoopHost;
use App\Shared\Infrastructure\Worker\WorkerRoles;
use App\Transcode\Infrastructure\Worker\MediaWorkerBootstrap;
use App\Transcode\Infrastructure\Worker\MediaWorkerEnvironment;
use App\Transcode\Infrastructure\Worker\MediaWorkerFailure;
use App\Transcode\Infrastructure\Worker\MediaWorkerRunner;
use Baander\Core\EnvironmentVariable;

// The compact control unit's private admitted child: the outbox relay, the scheduler and media in
// one process. Inherited configuration only, never reload Dotenv files.
ini_set('display_errors', '0');
ini_set('log_errors', '0');
$bootstrap = null;
$exitCode = 0;
try {
    require dirname(__DIR__) . '/vendor/autoload.php';
    $deploymentProfile = DeploymentProfile::fromEnvironment();
    ini_set('memory_limit', $deploymentProfile->phpHeapMiB() . 'M');
    $roles = WorkerRoles::fromEnvironment();
    sort($roles);
    if (PHP_SAPI !== 'cli' || count($_SERVER['argv'] ?? []) !== 1
        || $roles !== [WorkerRoles::MEDIA, WorkerRoles::RELAY, WorkerRoles::SCHEDULER]
        || getenv(EnvironmentVariable::BAANDER_SCHEDULED_CONSOLE_RESERVATION_BYTES) !== '0'
    ) {
        throw new RuntimeException('Control loops require private supervisor admission.');
    }
    $bootstrap = MediaWorkerBootstrap::fromEnvironment(MediaWorkerEnvironment::identity(), $deploymentProfile)
        ?? throw new RuntimeException('Control loops require inherited kernel configuration.');
    $container = $bootstrap->boot(static fn (string $environment, bool $debug): Kernel => new Kernel($environment, $debug));
    $media = $container->get('worker.media.runner');
    $scheduler = $container->get('scheduler.worker_runner');
    $outboxRelay = $container->get('worker.outbox_relay_loop');
    if (!$media instanceof MediaWorkerRunner || !$scheduler instanceof SchedulerWorkerRunner || !$outboxRelay instanceof OutboxRelayLoop) {
        throw new RuntimeException('Control loops are not configured.');
    }
    $media->prepare();
    new CooperativeLoopHost(
        ['media' => $media, 'scheduler' => $scheduler, 'outbox-relay' => $outboxRelay],
        CooperativeLoopHost::softHeapBytes($deploymentProfile->phpHeapMiB()),
        onRecycle: static function (string $reason) use ($bootstrap): void {
            $bootstrap->announce(['event' => 'worker_control_loops_recycling', 'reason' => $reason]);
        },
    )->runUntilSignalled(static function () use ($bootstrap): void {
        BootstrapMemory::release();
        $bootstrap->announce(['event' => 'worker_media_ready']);
    });
} catch (Throwable $error) {
    fwrite(STDERR, "Control loops failed; deployment reconciliation is required.\n");
    fwrite(STDERR, json_encode([
        'event' => 'worker_control_loops_failure',
        'exceptionClass' => $error::class,
        'sourceFile' => basename($error->getFile()),
        'sourceLine' => $error->getLine(),
        // Absent when the failure precedes the autoloader.
        ...(class_exists(MediaWorkerFailure::class) ? MediaWorkerFailure::reason($error) : []),
    ], JSON_INVALID_UTF8_SUBSTITUTE) . "\n");
    $exitCode = 1;
} finally {
    try {
        $bootstrap?->shutdown();
    } catch (Throwable) {
        fwrite(STDERR, "Control loops shutdown failed.\n");
        $exitCode = 1;
    }
}
exit($exitCode);
