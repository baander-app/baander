#!/usr/bin/env php
<?php

declare(strict_types=1);

use App\Shared\Infrastructure\Worker\WorkerSupervisorEntryPoint;
use App\Shared\Infrastructure\Worker\WorkerSupervisorRunner;
use Baander\Core\EnvironmentVariable;
use Symfony\Component\Dotenv\Dotenv;

// One worker unit's PID 1, without the kernel. The children never load Dotenv files, so the
// image's .env reaches them only through this process: some settings, such as FFMPEG_PATH,
// exist only there. Container variables take precedence, as for bin/console.
ini_set('display_errors', '0');
ini_set('log_errors', '0');
$project = dirname(__DIR__);
try {
    require $project . '/vendor/autoload.php';
    new Dotenv()->bootEnv($project . '/.env');
} catch (Throwable) {
    // Dotenv messages quote the offending line, which can hold a credential.
    fwrite(STDERR, "Worker supervisor cannot load its environment files.\n");
    exit(1);
}
$setting = static function (string $name): string {
    $value = $_SERVER[$name] ?? $_ENV[$name] ?? getenv($name);
    return is_string($value) ? $value : '';
};
exit(WorkerSupervisorEntryPoint::run(
    array_slice($_SERVER['argv'] ?? [], 1),
    static fn (): WorkerSupervisorRunner => new WorkerSupervisorRunner(
        $project,
        $setting(EnvironmentVariable::DATABASE_URL),
        $setting(EnvironmentVariable::DATABASE_CONTROL_URL),
    ),
    STDERR,
));
