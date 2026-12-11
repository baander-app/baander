#!/usr/bin/env php
<?php

declare(strict_types=1);

use App\Kernel;
use App\Shared\Application\DTO\DeploymentProfile;
use App\Shared\Infrastructure\Worker\BootstrapMemory;
use App\Transcode\Infrastructure\Worker\MediaWorkerBootstrap;
use App\Transcode\Infrastructure\Worker\MediaWorkerEnvironment;
use App\Transcode\Infrastructure\Worker\MediaWorkerFailure;
use App\Transcode\Infrastructure\Worker\MediaWorkerRunner;

// Private admitted child: inherited configuration only, never reload Dotenv files.
ini_set('display_errors', '0');
ini_set('log_errors', '0');
$bootstrap = null;
$exitCode = 0;
try {
    require dirname(__DIR__) . '/vendor/autoload.php';
    $deploymentProfile = DeploymentProfile::fromEnvironment();
    ini_set('memory_limit', $deploymentProfile->phpHeapMiB() . 'M');
    if (PHP_SAPI !== 'cli' || count($_SERVER['argv'] ?? []) !== 1) {
        throw new RuntimeException('Media requires private supervisor admission.');
    }
    $bootstrap = MediaWorkerBootstrap::fromEnvironment(MediaWorkerEnvironment::identity(), $deploymentProfile)
        ?? throw new RuntimeException('Media requires inherited kernel configuration.');
    $container = $bootstrap->boot(static fn (string $environment, bool $debug): Kernel => new Kernel($environment, $debug));
    $runner = $container->get('worker.media.runner');
    if (!$runner instanceof MediaWorkerRunner) {
        throw new RuntimeException('Media runner is not configured.');
    }
    $runner->runUntilSignalled(static function () use ($bootstrap): void {
        BootstrapMemory::release();
        $bootstrap->announce(['event' => 'worker_media_ready']);
    });
} catch (Throwable $error) {
    fwrite(STDERR, "Media worker failed; deployment reconciliation is required.\n");
    fwrite(STDERR, json_encode([
        'event' => 'worker_media_failure',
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
        fwrite(STDERR, "Media worker shutdown failed.\n");
        $exitCode = 1;
    }
}
exit($exitCode);
