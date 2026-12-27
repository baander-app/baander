<?php

declare(strict_types=1);

// Opens the library files a media command reads and replaces itself with the command, which reads
// them through the open descriptors:
//
//   open-media-input.php PATH... -- PROGRAM ARGUMENT...
//
// Each PATH is the real path the library resolved. The command does not run when one of them now
// leads elsewhere or is no regular file. It loads no autoloader, so `php -n` runs it.
require dirname(__DIR__) . '/src/Shared/Application/Service/OpenedFile.php';

use App\Shared\Application\Service\OpenedFile;

$arguments = array_slice($_SERVER['argv'], 1);
$end = array_search('--', $arguments, true);
$command = $end === false ? [] : array_slice($arguments, $end + 1);
if ($command === []) {
    fwrite(STDERR, "Usage: open-media-input.php PATH... -- PROGRAM ARGUMENT...\n");
    exit(2);
}
$files = [];
foreach (array_slice($arguments, 0, $end) as $path) {
    $file = OpenedFile::at($path);
    if ($file === null) {
        fwrite(STDERR, sprintf("The media source is missing, or no longer the file that was resolved: %s\n", $path));
        exit(1);
    }
    $files[$path] = $file;
}
foreach ($command as $index => $argument) {
    if ($argument === '-i' && isset($files[$command[$index + 1] ?? ''])) {
        $command[$index + 1] = $files[$command[$index + 1]]->path();
    }
}
if (!str_contains($command[0], '/')) {
    $directory = array_find(
        explode(':', (string) getenv('PATH')),
        static fn (string $directory): bool => is_executable($directory . '/' . $command[0]),
    );
    $command[0] = $directory . '/' . $command[0];
}
@pcntl_exec($command[0], array_slice($command, 1));
fwrite(STDERR, sprintf("%s could not be executed: %s\n", $command[0], pcntl_strerror(pcntl_get_last_error())));
exit(1);
