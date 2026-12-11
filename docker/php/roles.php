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
 * Baander\Core\PhpRole names each role for the code that starts its processes.
 */
return [
    // One Swoole server process with no preload: nothing shares its OPcache segment.
    'log-agent' => ['extensions' => ['sockets', 'swoole', 'zip'], 'opcache' => false],
];
