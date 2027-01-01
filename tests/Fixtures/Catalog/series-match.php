<?php

declare(strict_types=1);

/** Child process of EpisodeMergeRaceTest: the match of a series in a session that can wait for the members' of the test. */

use App\Tests\Fixtures\Catalog\SeriesOnDisk;
use App\Tests\Fixtures\Shared\JobKernel;
use Symfony\Component\Dotenv\Dotenv;

require dirname(__DIR__, 3) . '/vendor/autoload.php';

$_SERVER['APP_ENV'] = $_ENV['APP_ENV'] = 'test';
new Dotenv()->bootEnv(dirname(__DIR__, 3) . '/.env');

[, $directory, $application, $library, $folder, $series, $episodes] = $_SERVER['argv'];
$kernel = JobKernel::start($directory, SeriesOnDisk::SERVICES);
$connection = $kernel->connection();
$connection->executeQuery("SELECT set_config('application_name', ?, false)", [$application])->free();
$connection->executeStatement("SET lock_timeout = '10s'");

echo json_encode(['matched' => SeriesOnDisk::of($connection, $library, $folder, $series)->match($kernel, SeriesOnDisk::metadata((int) $episodes))], JSON_THROW_ON_ERROR);
