<?php

declare(strict_types=1);

namespace Baander\DevEnvironment\Tests\Support;

/** Installs the stateful Docker stand-in under Fixtures/removal-docker.php. */
final class RemovalDocker
{
    /** @param string $stateDirectory Where the fixture keeps its inventories and call log */
    public static function install(string $path, string $stateDirectory): string
    {
        is_dir(dirname($path)) || mkdir(dirname($path), 0700);
        file_put_contents(
            $path,
            '#!' . PHP_BINARY . "\n<?php\n\$_SERVER['argv'] = [\$_SERVER['argv'][0], " . var_export($stateDirectory, true) . ", ...array_slice(\$_SERVER['argv'], 1)]"
            . ";\nrequire " . var_export(dirname(__DIR__) . '/Fixtures/removal-docker.php', true) . ";\n",
        );
        chmod($path, 0700);
        return $path;
    }
}
