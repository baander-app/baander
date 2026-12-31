<?php

declare(strict_types=1);

use App\Transcode\Infrastructure\Book\Reader\BookReader;

// The disc runtime's launcher opens this file, the folder below and a scratch folder to this process, and nothing else.
spl_autoload_register(static function (string $class): void {
    $prefix = 'App\\Transcode\\Infrastructure\\Book\\';
    if (str_starts_with($class, $prefix)) {
        $name = substr($class, strlen($prefix));
        require dirname(__DIR__) . '/src/Transcode/Infrastructure/Book/' . str_replace('\\', '/', $name) . '.php';
    }
});

exit(BookReader::main(array_slice($_SERVER['argv'], 1)));
