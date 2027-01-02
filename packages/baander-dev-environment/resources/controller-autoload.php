<?php

declare(strict_types=1);

/*
 * Loads the development controller's classes from the packages beside this one. Packages and
 * prefixes come from their Composer manifests, so a checkout, the source of a release and an
 * installed copy all load their own code, without a vendor directory.
 */
(static function (): void {
    $packages = dirname(__DIR__, 2);
    $prefixes = [];
    $known = [];
    $pending = ['baander/dev-environment'];
    while ($pending !== []) {
        $name = array_pop($pending);
        if (isset($known[$name])) {
            continue;
        }
        $known[$name] = true;
        $root = $packages . '/' . str_replace('/', '-', $name);
        $content = @file_get_contents($root . '/composer.json');
        if ($content === false) {
            throw new RuntimeException('The development controller needs the local package ' . $name . ', which is not at ' . $root . '.');
        }
        $manifest = json_decode($content, true, flags: JSON_THROW_ON_ERROR);
        foreach ($manifest['autoload']['psr-4'] as $prefix => $directory) {
            $prefixes[$prefix] = $root . '/' . rtrim($directory, '/');
        }
        foreach (array_keys($manifest['require']) as $required) {
            if (str_starts_with($required, 'baander/')) {
                $pending[] = $required;
            } elseif ($required !== 'php' && !str_starts_with($required, 'ext-')) {
                throw new RuntimeException('The development controller runs without a vendor directory, but ' . $name . ' requires ' . $required . '.');
            }
        }
    }
    spl_autoload_register(static function (string $class) use ($prefixes): void {
        foreach ($prefixes as $prefix => $directory) {
            if (str_starts_with($class, $prefix)) {
                $relative = substr($class, strlen($prefix));
                $file = $directory . '/' . strtr($relative, '\\', '/') . '.php';
                if (is_file($file)) {
                    require $file;
                }
                return;
            }
        }
    });
})();
