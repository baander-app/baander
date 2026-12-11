<?php

declare(strict_types=1);

/*
 * The PHP roles: processes that start with `php -n -c <role ini>` and so load less than the
 * image's default configuration. role-inis.php writes one ini per entry at image build.
 *
 * `extensions` names the shared extensions the role's own code calls; PHP's static extensions
 * load in every process. They load in the order the default configuration loads them, so the
 * order here does not matter. `opcache` false leaves the OPcache settings out and turns
 * OPcache off for the CLI.
 *
 * Only processes that run without the Symfony kernel take a role: their code is the entry
 * script, the classes it reaches and Composer's autoload files, all of which a scan can read.
 * A process that boots the kernel runs whatever services and handlers the container wires, so
 * it keeps the default configuration, as does every PHP process a role's process starts. A
 * missing extension fails when its code runs, not at build.
 *
 * The worker roles keep OPcache on, as the default configuration has it: turning it off trades
 * each process's OPcache memory for compile time at every start, a change of its own apart from
 * loading fewer extensions.
 *
 * Baander\Core\PhpRole names each role for the code that starts its processes.
 */
return [
    // One Swoole server process with no preload: nothing shares its OPcache segment.
    'log-agent' => ['extensions' => ['sockets', 'swoole', 'zip'], 'opcache' => false],
    // Each worker unit's PID 1: signal handling and its pcntl_exec exit, the database time-zone
    // check through PDO, and the readiness observation's phpredis client, built against igbinary.
    'worker-supervisor' => ['extensions' => ['igbinary', 'pcntl', 'pdo_pgsql', 'redis'], 'opcache' => true],
    // The execution unit's native execution daemon: signal handling and the SIG* constants.
    'native-manager' => ['extensions' => ['pcntl'], 'opcache' => true],
    // The control unit's autoscaler: signal handling and the phpredis queue sample.
    'autoscaler' => ['extensions' => ['igbinary', 'pcntl', 'redis'], 'opcache' => true],
    // One lease operation per process, through Doctrine DBAL's PDO PostgreSQL driver.
    'lease-agent' => ['extensions' => ['pdo_pgsql'], 'opcache' => true],
];
