#!/usr/bin/env php
<?php

declare(strict_types=1);

/*
 * Writes one ini per entry of roles.php into the directory the first argument names, then
 * checks each one. Run it under the stage's default configuration, after the stage's last
 * change to php.ini or the scanned directory: a role's process reads its own file alone, so a
 * later change reaches it only through another run.
 *
 * A role ini repeats the default configuration's php.ini and settings files in load order,
 * then the loaders of the role's extensions in the order the default configuration runs them.
 * A role without OPcache leaves out each settings file that sets only OPcache directives and
 * sets opcache.enable_cli to 0.
 *
 * The check starts PHP from each file and fails unless the process starts without a
 * diagnostic, reads that file and nothing scanned, loads exactly PHP's static extensions and
 * the role's, caches scripts with OPcache exactly when the role keeps it, has the URL wrappers
 * off and has the default configuration's memory limit.
 */

const LOADER_KEYS = ['extension', 'zend_extension'];

/** Reports a started process's configuration as JSON; the OPcache probe mirrors the image's CLI OPcache gate. */
const PROBE = <<<'PHP'
$cached = false;
if (opcache_get_status(false)['opcache_enabled'] ?? false) {
    $script = tempnam(sys_get_temp_dir(), 'baander-role-opcache-');
    try {
        file_put_contents($script, "<?php return 42;\n");
        touch($script, time() - 10);
        $cached = opcache_compile_file($script) && opcache_is_script_cached($script);
    } finally {
        unlink($script);
    }
}
echo json_encode([
    'ini' => php_ini_loaded_file(),
    'scanned' => php_ini_scanned_files(),
    'extensions' => [...get_loaded_extensions(), ...get_loaded_extensions(true)],
    'opcache' => $cached,
    'opcacheCli' => ini_get('opcache.enable_cli'),
    'urlFopen' => ini_get('allow_url_fopen'),
    'memoryLimit' => ini_get('memory_limit'),
], JSON_THROW_ON_ERROR);
PHP;

function fail(string $message): never
{
    fwrite(STDERR, $message . "\n");
    exit(1);
}

function contents(string $path): string
{
    return file_get_contents($path) ?: fail('Cannot read ' . $path . '.');
}

/** @return list<array{string, string}> Each directive's lowercased key and its line, without comments and section headers. */
function directives(string $content): array
{
    $directives = [];
    foreach (preg_split('/\R/', $content) ?: [] as $line) {
        $line = trim($line);
        if ($line !== '' && !str_starts_with($line, ';') && !str_starts_with($line, '[')) {
            $directives[] = [strtolower(trim(strstr($line, '=', true) ?: $line)), $line];
        }
    }

    return $directives;
}

/** The extension a loader line names: `extension=swoole`, `extension="/path/swoole.so"` and `zend_extension=xdebug` alike. */
function extensionName(string $line): string
{
    return substr($line, strpos($line, '=') + 1)
        |> (static fn(string $value): string => trim($value, " \t\"'"))
        |> basename(...)
        |> (static fn(string $file): string => preg_replace('/\.so\z/', '', $file) ?? $file)
        |> strtolower(...);
}

/**
 * The scanned files of the default configuration in load order, split into the files that only
 * load extensions and the files that only set directives.
 *
 * @return array{loaders: array<string, string>, settings: array<string, string>} Loader lines by extension; settings contents by path.
 */
function scannedConfiguration(): array
{
    $files = (php_ini_scanned_files() ?: '')
        |> (static fn(string $list): array => explode(',', $list))
        |> (static fn(array $paths): array => array_map(trim(...), $paths))
        |> array_filter(...);
    $loaders = [];
    $settings = [];
    foreach ($files as $file) {
        $content = contents($file);
        $directives = directives($content);
        $loads = array_filter($directives, static fn(array $directive): bool => in_array($directive[0], LOADER_KEYS, true));
        if ($loads === []) {
            $settings[$file] = $content;
        } elseif (count($loads) === count($directives)) {
            foreach ($loads as [, $line]) {
                $loaders[extensionName($line)] = $line;
            }
        } else {
            fail($file . ' both loads an extension and sets a directive; a role ini takes one or the other.');
        }
    }

    return ['loaders' => $loaders, 'settings' => $settings];
}

/** Whether a settings file sets OPcache directives and nothing else. */
function configuresOnlyOpcache(string $content): bool
{
    $keys = array_column(directives($content), 0);

    return $keys !== [] && array_all($keys, static fn(string $key): bool => str_starts_with($key, 'opcache.'));
}

/**
 * @param array{extensions: list<string>, opcache: bool} $role
 * @param array{loaders: array<string, string>, settings: array<string, string>} $scanned
 */
function roleIni(string $name, array $role, string $php, array $scanned, string $path): string
{
    $missing = array_diff($role['extensions'], array_keys($scanned['loaders']));
    if ($missing !== []) {
        fail('The default configuration loads no ' . implode(', ', $missing) . ' for the ' . $name . ' role.');
    }
    $sections = [
        '; Generated at image build by role-inis.php for the ' . $name . " role from the default configuration.\n"
        . '; Start its processes with `php -n -c ' . $path . "`. A change to php.ini or the scanned\n"
        . "; directory reaches this file only through another run of the generator.\n",
        '; ' . $php . "\n" . contents($php),
    ];
    foreach ($scanned['settings'] as $file => $content) {
        if ($role['opcache'] || !configuresOnlyOpcache($content)) {
            $sections[] = '; ' . $file . "\n[PHP]\n" . $content;
        }
    }
    $loaders = array_filter($scanned['loaders'], static fn(string $extension): bool => in_array($extension, $role['extensions'], true), ARRAY_FILTER_USE_KEY);
    $sections[] = '; The ' . $name . " role\n[PHP]\n" . ($role['opcache'] ? '' : "opcache.enable_cli = 0\n") . implode("\n", $loaders) . "\n";

    return implode("\n", $sections);
}

/**
 * @param list<string> $command
 * @return array<string, mixed> The JSON object the process printed.
 */
function report(array $command): array
{
    $process = proc_open($command, [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if ($process === false) {
        fail('Cannot start ' . implode(' ', $command) . '.');
    }
    $output = stream_get_contents($pipes[1]);
    $errors = stream_get_contents($pipes[2]);
    $status = proc_close($process);
    $report = json_decode((string) $output, true);
    if ($status !== 0 || $errors !== '' || !is_array($report)) {
        fail(implode(' ', array_slice($command, 0, 4)) . ' exited ' . $status . " with:\n" . $output . $errors);
    }

    return $report;
}

/**
 * @param list<string> $extensions
 * @return list<string> The names lowercased, once each, sorted.
 */
function normalized(array $extensions): array
{
    $names = array_map(strtolower(...), $extensions) |> array_unique(...);
    sort($names);

    return $names;
}

/**
 * @param array{extensions: list<string>, opcache: bool} $role
 * @param list<string> $static
 * @return list<string> What the started process gets wrong.
 */
function problems(string $path, array $role, array $static): array
{
    $report = report([PHP_BINARY, '-n', '-c', $path, '-r', PROBE]);
    $expected = normalized([...$static, ...$role['extensions']]);
    $loaded = normalized($report['extensions']);
    $extra = array_diff($loaded, $expected);
    $lacking = array_diff($expected, $loaded);

    return array_keys(array_filter([
        'it reads ' . var_export($report['ini'], true) . ', not ' . $path => $report['ini'] !== $path,
        'it also reads scanned files' => $report['scanned'] !== false,
        'it loads ' . implode(', ', $extra) . ' beyond its extensions' => $extra !== [],
        'it lacks ' . implode(', ', $lacking) => $lacking !== [],
        $role['opcache'] ? 'OPcache does not cache its scripts' : 'OPcache is not off for the CLI'
            => $role['opcache'] ? $report['opcache'] !== true : ($report['opcache'] !== false || $report['opcacheCli'] !== '0'),
        'the URL wrappers are on' => filter_var($report['urlFopen'], FILTER_VALIDATE_BOOL),
        'its memory limit ' . $report['memoryLimit'] . ' differs from the default ' . ini_get('memory_limit') => $report['memoryLimit'] !== ini_get('memory_limit'),
    ]));
}

$directory = $argv[1] ?? '';
if (!str_starts_with($directory, '/')) {
    fail('Usage: role-inis.php <absolute directory for the role inis>');
}
/** @var array<string, array{extensions: list<string>, opcache: bool}> $roles */
$roles = require __DIR__ . '/roles.php';
$php = php_ini_loaded_file() ?: fail('The default configuration loads no php.ini.');
$scanned = scannedConfiguration();
if (!is_dir($directory) && !mkdir($directory, 0755, true) && !is_dir($directory)) {
    fail('Cannot create ' . $directory . '.');
}
foreach (glob($directory . '/*.ini') ?: [] as $stale) {
    unlink($stale);
}
foreach ($roles as $name => $role) {
    $path = $directory . '/' . $name . '.ini';
    if (file_put_contents($path, roleIni($name, $role, $php, $scanned, $path)) === false || !chmod($path, 0644)) {
        fail('Cannot write ' . $path . '.');
    }
}
$static = report([PHP_BINARY, '-n', '-r', 'echo json_encode([...get_loaded_extensions(), ...get_loaded_extensions(true)]);']);
$failures = [];
foreach ($roles as $name => $role) {
    foreach (problems($directory . '/' . $name . '.ini', $role, array_values($static)) as $problem) {
        $failures[] = 'The ' . $name . ' role ini: ' . $problem . '.';
    }
}
if ($failures !== []) {
    fail(implode("\n", $failures));
}
echo 'Role inis checked: ', implode(', ', array_keys($roles)), "\n";
