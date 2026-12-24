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
     * Agent HTTP and isolated log SQL must yield while waiting for I/O.
     *
     * The hooks for PHP's network streams stay off. The TLS streams they install check no
     * certificate that the stream context does not ask them to, and the SMTP and Redis clients
     * leave that to PHP's defaults: with SWOOLE_HOOK_ALL, mail and its password go to a server
     * with any certificate.
     */
    public static function logQuery(): int
    {
        return SWOOLE_HOOK_NATIVE_CURL | SWOOLE_HOOK_PROC;
    }
}
