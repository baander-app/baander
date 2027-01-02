<?php

declare(strict_types=1);

// Prints each name that a source file of the controller's packages uses and that PHP, its
// extensions and the controller's own loader do not know, as "file: name".
[, $source] = $_SERVER['argv'];
require $source . '/packages/baander-dev-environment/resources/controller-autoload.php';

$knows = static fn(string $name): bool => class_exists($name) || interface_exists($name) || trait_exists($name) || enum_exists($name)
    || function_exists($name) || defined($name);
$packages = ['baander/dev-environment'];
for ($index = 0; isset($packages[$index]); ++$index) {
    $root = $source . '/packages/' . str_replace('/', '-', $packages[$index]);
    $manifest = json_decode((string) file_get_contents($root . '/composer.json'), true, flags: JSON_THROW_ON_ERROR);
    $required = array_filter(array_keys($manifest['require']), static fn(string $name): bool => str_starts_with($name, 'baander/'));
    array_push($packages, ...array_diff($required, $packages));
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/src', FilesystemIterator::SKIP_DOTS)) as $file) {
        if ($file->getExtension() !== 'php') {
            continue;
        }
        $names = [];
        $import = '';
        foreach (PhpToken::tokenize((string) file_get_contents($file->getPathname())) as $token) {
            if ($token->is(T_NAME_FULLY_QUALIFIED)) {
                $names[] = ltrim($token->text, '\\');
            } elseif ($token->is(T_USE)) {
                $import = 'use';
            } elseif ($import === 'use' && $token->is([T_NAME_QUALIFIED, T_STRING])) {
                // An import; the variables that a closure uses are no names.
                $names[] = $token->text;
                $import = '';
            } elseif (!$token->is([T_WHITESPACE, T_FUNCTION, T_CONST])) {
                $import = '';
            }
        }
        foreach (array_unique($names) as $name) {
            if (!$knows($name)) {
                echo substr($file->getPathname(), strlen($source) + 1), ': ', $name, "\n";
            }
        }
    }
}
