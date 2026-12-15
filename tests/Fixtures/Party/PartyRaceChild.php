<?php

declare(strict_types=1);

namespace App\Tests\Fixtures\Party;

/**
 * A child process that runs one party command over its own PostgreSQL session, so it can wait on a
 * lock the test process or another child holds. Its output and errors go to one temporary file,
 * and its session carries a unique application name, by which pg_stat_activity finds it.
 */
final class PartyRaceChild
{
    /**
     * Starts the script with the schema, the application name and the arguments.
     *
     * @param string $script a script beside this class, such as party-join.php
     * @param string $prefix starts the application name
     *
     * @return array{process: resource, output: resource, application: string}
     */
    public static function start(string $script, string $prefix, string $schema, string ...$arguments): array
    {
        $application = $prefix . (random_bytes(6) |> bin2hex(...));
        $output = tmpfile();
        if ($output === false) {
            throw new \RuntimeException('Cannot create the child\'s output.');
        }
        $process = proc_open(
            [PHP_BINARY, __DIR__ . '/' . $script, $schema, $application, ...$arguments],
            [0 => ['file', '/dev/null', 'r'], 1 => $output, 2 => $output],
            $pipes,
        );
        if (!is_resource($process)) {
            fclose($output);
            throw new \RuntimeException('Cannot start the child.');
        }

        return ['process' => $process, 'output' => $output, 'application' => $application];
    }
}
