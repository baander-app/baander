#!/usr/bin/env php
<?php

declare(strict_types=1);

use App\Kernel;
use App\Scheduler\Infrastructure\Process\SchedulerWorkerRunner;
use App\Shared\Application\DTO\DeploymentProfile;
use App\Shared\Infrastructure\Event\OutboxRelayLoop;
use App\Shared\Infrastructure\Worker\CooperativeLoopHost;
use App\Shared\Infrastructure\Worker\NativeExecutionClient;
use App\Shared\Infrastructure\Worker\NativeExecutionClientInterface;
use App\Shared\Infrastructure\Worker\WorkerRoles;
use App\Transcode\Infrastructure\FFmpeg\HardwareCapabilitiesProber;
use App\Transcode\Infrastructure\FFmpeg\ProcessExecutor;
use App\Transcode\Infrastructure\FFmpeg\WorkerEncoderCapabilitiesSnapshotStore;
use App\Transcode\Infrastructure\Worker\DoctrineMediaWorkerAuthority;
use App\Transcode\Infrastructure\Worker\MediaWorkerEnvironment;
use App\Transcode\Infrastructure\Worker\MediaWorkerFailure;
use App\Transcode\Infrastructure\Worker\MediaWorkerRunner;
use Baander\Core\EnvironmentVariable;

// The compact control unit's private admitted child: the outbox relay, the scheduler and media in
// one process. Inherited configuration only, never reload Dotenv files.
ini_set('display_errors', '0');
ini_set('log_errors', '0');
$kernel = null;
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
    $identity = MediaWorkerEnvironment::identity();
    $environment = getenv(EnvironmentVariable::APP_ENV);
    $debug = getenv(EnvironmentVariable::APP_DEBUG);
    $controlDatabaseUrl = getenv(EnvironmentVariable::DATABASE_CONTROL_URL);
    if (!is_string($environment) || preg_match('/\A[A-Za-z0-9_-]{1,64}\z/D', $environment) !== 1
        || !in_array($debug, ['0', '1'], true) || !is_string($controlDatabaseUrl) || $controlDatabaseUrl === ''
    ) {
        throw new RuntimeException('Control loops require inherited kernel configuration.');
    }
    ProcessExecutor::requireNativeExecution();
    $native = NativeExecutionClient::fromEnvironment('media-control', $identity->launchGeneration);
    if (($native->handshake()['ready'] ?? null) !== true) {
        throw new RuntimeException('Native execution peer is not ready.');
    }
    ProcessExecutor::configureNativeExecution($native);
    $authority = DoctrineMediaWorkerAuthority::fromDsn($controlDatabaseUrl);
    $authority->assertActive();
    $kernel = new Kernel($environment, $debug === '1');
    $kernel->boot();
    $container = $kernel->getContainer();
    $container->set(NativeExecutionClientInterface::class, $native);
    if ($deploymentProfile->videoEncoderSlots > 0) {
        $prober = $container->get('worker.media.hardware_prober');
        if (!$prober instanceof HardwareCapabilitiesProber) {
            throw new RuntimeException('Media hardware prober is not configured.');
        }
        $profile = $prober->probeForWorker();
        $authority->assertActive();
        $snapshots = $container->get('worker.media.encoder_snapshot_store');
        if (!$snapshots instanceof WorkerEncoderCapabilitiesSnapshotStore) {
            throw new RuntimeException('Media encoder snapshot store is not configured.');
        }
        $snapshots->publish($profile, $prober->getBitrateMultiplier(), $identity->bootId . ':' . $identity->launchGeneration);
    }
    $media = $container->get('worker.media.runner');
    $scheduler = $container->get('scheduler.worker_runner');
    $outboxRelay = $container->get('worker.outbox_relay_loop');
    if (!$media instanceof MediaWorkerRunner || !$scheduler instanceof SchedulerWorkerRunner || !$outboxRelay instanceof OutboxRelayLoop) {
        throw new RuntimeException('Control loops are not configured.');
    }
    $launch = [
        'deploymentId' => $identity->namespace,
        'supervisorBootId' => $identity->bootId,
        'workerId' => $identity->workerId,
        'generation' => $identity->launchGeneration,
    ];
    // Standard output carries only lifecycle events: readiness and the start of a planned recycle.
    $event = static function (array $frame) use ($launch): void {
        fwrite(STDOUT, json_encode([...$frame, 'pid' => getmypid(), 'identity' => $launch], JSON_THROW_ON_ERROR) . "\n");
    };
    $media->prepare();
    new CooperativeLoopHost(
        ['media' => $media, 'scheduler' => $scheduler, 'outbox-relay' => $outboxRelay],
        CooperativeLoopHost::softHeapBytes($deploymentProfile->phpHeapMiB()),
        onRecycle: static function (string $reason) use ($event): void {
            $event(['event' => 'worker_control_loops_recycling', 'reason' => $reason]);
        },
    )->runUntilSignalled(static function () use ($event): void {
        $event(['event' => 'worker_media_ready']);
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
        $kernel?->shutdown();
    } catch (Throwable) {
        fwrite(STDERR, "Control loops shutdown failed.\n");
        $exitCode = 1;
    }
}
exit($exitCode);
