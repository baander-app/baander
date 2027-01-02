<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Swoole;

/**
 * Runtime hook flags for the Swoole server, as methods rather than class constants: PHP
 * evaluates every class constant when a class is instantiated or reflected, as the container's
 * resource check does, and Swoole's constants do not exist where the extension is not loaded.
 */
final class HookFlags
{
    /**
     * What a web worker waits for without holding up its other requests: HTTP calls through curl,
     * child processes and sleeps. Libraries pause with PHP's own sleep functions; the OpenTelemetry
     * exporter does between its retries, for as long as the collector's Retry-After says.
     *
     * The hooks for PHP's network streams stay off. The TLS streams they install check no
     * certificate that the stream context does not ask them to, and the SMTP and Redis clients
     * leave that to PHP's defaults: with SWOOLE_HOOK_ALL, mail and its password go to a server
     * with any certificate.
     *
     * @param bool $queriesYield whether a query that waits lets the worker's other requests go on (WEB_QUERIES_YIELD).
     *                           The process can query PostgreSQL in coroutines only from then on.
     */
    public static function webServer(bool $queriesYield = false): int
    {
        return SWOOLE_HOOK_NATIVE_CURL | SWOOLE_HOOK_PROC | SWOOLE_HOOK_SLEEP | ($queriesYield ? SWOOLE_HOOK_PDO_PGSQL : 0);
    }
}
