#!/usr/bin/env php
<?php

declare(strict_types=1);

require __DIR__ . '/bootstrap.php';

use Baander\Configuration\ToolingConfiguration;
use Baander\DevQualification\Acceptance\Support;
use Baander\Process\Execution\CompletionPolicy;
use Baander\Process\Execution\EngineExecutor;
use Baander\Process\Execution\ExecutionContext;
use Baander\Process\Execution\ProcessSpec;
use Baander\Process\Runtime\Requirements;

$profile = null;
$executor = null;
try {
    Requirements::check();
    Support::check((getenv('BAANDER_TEST_IMAGE') ?: '') !== '', 'BAANDER_TEST_IMAGE must name the worker image built from this checkout.');
    $environment = getenv();
    $profile = tempnam(sys_get_temp_dir(), 'baander-recovery-profile-');
    Support::check(is_string($profile), 'Cannot create the recovery deployment profile.');
    $settings = ['capability' => 'transcode', 'webWorkers' => 4, 'doctrinePoolSlots' => 10,
        'ordinaryConsumerLimit' => 4, 'sharedCopySlots' => 0, 'videoEncoderSlots' => 1,
        'audioEncoderSlots' => 1, 'hardware' => null];
    $contents = json_encode($settings, JSON_THROW_ON_ERROR);
    Support::check(file_put_contents($profile, $contents) === strlen($contents), 'Cannot write the recovery deployment profile.');
    $environment['BAANDER_TEST_DEPLOYMENT_PROFILE'] = $profile;
    $environment['BAANDER_TEST_MOVIE_RECOVERY'] = '1';
    $environment['BAANDER_TEST_TWO_COMMAND'] = '1';
    $environment['BAANDER_TEST_TWO_COMMAND_CHECKPOINT'] = __DIR__ . '/test-two-command-browser-checkpoint.sh';
    $environment['BAANDER_WORKER_PRODUCTION_TIMEOUT_ACTIVE'] = '1';
    $environment['BAANDER_WORKER_OPERATOR_TIMEOUT_ACTIVE'] = '1';
    $configuration = ToolingConfiguration::forRepository(dirname(__DIR__), $environment);
    $executor = new EngineExecutor(ExecutionContext::bounded($configuration->budgets->seconds('workerCapacity'), $environment));
    $result = $executor->run(new ProcessSpec(
        ['bash', 'scripts/test-worker-production-container.sh'],
        cwd: dirname(__DIR__),
        environment: $environment,
        timeout: null,
        passthrough: true,
        processGroup: true,
    ), new CompletionPolicy(null));
    $status = $result->exitCode;
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage() . "\n");
    $status = $error->getCode() > 0 && $error->getCode() < 256 ? $error->getCode() : 1;
} finally {
    $executor?->close();
    if (is_string($profile)) {
        unlink($profile);
    }
}
exit($status);
