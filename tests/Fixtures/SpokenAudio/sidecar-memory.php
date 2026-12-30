<?php

declare(strict_types=1);

/*
 * Child process of SidecarMemoryTest: reads a crafted JSON file with the production readers of podcasts
 * and books, under the memory limit that its parent sets.
 *
 * Arguments: what the file repeats, and how many bytes it has.
 * Prints "read" when both readers came back.
 */

use App\SpokenAudio\Infrastructure\BookSidecars;
use App\SpokenAudio\Infrastructure\PodcastSidecars;

require dirname(__DIR__, 3) . '/vendor/autoload.php';

[, $repeated, $bytes] = array_map(strval(...), $_SERVER['argv'] ?? []);
$count = intdiv((int) $bytes - 40, strlen($repeated) + 1);
$json = '{"title": "Pier", "formats": [' . str_repeat($repeated . ',', $count) . '0]}';

foreach ([[PodcastSidecars::class, 'fromInfo', $json], [BookSidecars::class, 'fromJson', substr($json, 0, 1_048_576)]] as [$class, $method, $text]) {
    new ReflectionMethod($class, $method)->invoke(null, $text);
}

echo 'read';
