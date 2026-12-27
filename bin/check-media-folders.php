#!/usr/bin/env php
<?php

declare(strict_types=1);

// Checks folders of the host before they become media folders. The installer and the deployment
// preset run it in the application image, so that both refuse for the same reasons in the same words:
//
//   check-media-folders.php paths [--docker=PATH] [--installation=PATH] NAME=PATH...
//       judges names and paths before anything is mounted
//   check-media-folders.php mounted [--saved] NAME=PATH
//       looks into the folder mounted at /media/NAME; keys and sockets in a saved one are printed only
//   check-media-folders.php refusal [--timeout] NAME=PATH
//       explains why Docker did not mount the folder, from Docker's message on standard input
//
// It prints one reason per line. It exits with 3 when a folder cannot be used as it is now, and with
// 4 when mounting it would expose or endanger the computer. It loads no autoloader, so `php -n` runs it.
require dirname(__DIR__) . '/packages/baander-core/src/MediaFolders.php';
require dirname(__DIR__) . '/packages/baander-core/src/MediaFolderProbe.php';

use Baander\Core\MediaFolderProbe;
use Baander\Core\MediaFolders;

$usage = static function (): never {
    fwrite(STDERR, "Usage: check-media-folders.php paths|mounted|refusal NAME=PATH...\n");
    exit(2);
};
$arguments = array_slice($_SERVER['argv'], 1);
$mode = array_shift($arguments);
$options = [];
while (str_starts_with($arguments[0] ?? '', '--')) {
    $option = substr(array_shift($arguments), 2);
    [$option, $value] = array_pad(explode('=', $option, 2), 2, '');
    $options[$option] = $value;
}
if ($arguments === []) {
    $usage();
}
$folders = [];
$malformed = [];
foreach ($arguments as $argument) {
    [$name, $folder] = array_pad(explode('=', $argument, 2), 2, null);
    if ($folder === null || isset($folders[$name])) {
        $malformed[] = sprintf($folder === null
            ? '"%s" is not a media folder. Write its name and its path, for example music=/srv/music.'
            : 'Two media folders have the name %s. Give one of them another name.', MediaFolders::printable($name));
        continue;
    }
    $folders[$name] = $folder;
}
if ($malformed !== [] && $mode !== 'paths') {
    $usage();
}
$name = (string) array_key_first($folders);
$status = MediaFolderProbe::REFUSED;
try {
    if ($mode === 'paths') {
        $problems = [...$malformed, ...array_values(MediaFolders::problems($folders, dirname(__DIR__), array_filter([
            'Docker' => $options['docker'] ?? '',
            'this installation of Bånder' => $options['installation'] ?? '',
        ])))];
    } elseif ($mode === 'mounted') {
        $probe = MediaFolderProbe::current();
        $forbidden = $probe->misplaced($name, $folders[$name]);
        $problem = $forbidden ?? $probe->problem($name, $folders[$name]);
        $contents = $problem === null ? $probe->contents($name, $folders[$name]) : null;
        $problems = array_filter([$problem ?? $contents]);
        $status = match (true) {
            $forbidden !== null => MediaFolderProbe::FORBIDDEN,
            $contents !== null && isset($options['saved']) => 0,
            default => MediaFolderProbe::REFUSED,
        };
    } elseif ($mode === 'refusal') {
        $message = isset($options['timeout']) ? '' : (string) stream_get_contents(STDIN);
        $problems = [isset($options['timeout']) ? MediaFolderProbe::timeoutProblem($folders[$name]) : MediaFolderProbe::dockerProblem($folders[$name], $message)];
        $status = MediaFolderProbe::unprotected($folders[$name], $message) ? MediaFolderProbe::FORBIDDEN : $status;
    } else {
        $usage();
    }
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage() . "\n");
    exit(1);
}
foreach ($problems as $problem) {
    fwrite(STDOUT, $problem . "\n");
}
exit($problems === [] ? 0 : $status);
