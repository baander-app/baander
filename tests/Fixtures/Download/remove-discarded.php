<?php

declare(strict_types=1);

/** Child process of DownloadFilesRemovalTest, which kills it while it removes files. Argument: the convert storage. */

use App\Download\Infrastructure\DownloadFiles;

require dirname(__DIR__, 3) . '/vendor/autoload.php';

new DownloadFiles((string) $_SERVER['argv'][1])->removeDiscarded();
