<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Process;

/**
 * A command for proc_open() that closes every inherited file but the three standard ones before it starts the
 * program. A child process would otherwise keep the worker's sockets to clients and databases open.
 */
final class ChildCommand
{
    private const string CLOSE_DESCRIPTORS = 'for fd in /proc/$$/fd/*; do fd=${fd##*/}; '
        . 'if [ "$fd" -gt 2 ]; then eval "exec $fd>&-"; fi; done; exec "$@"';

    /**
     * @param non-empty-list<string> $command
     * @return non-empty-list<string>
     */
    public static function withoutInheritedFiles(array $command): array
    {
        return ['/bin/bash', '-c', self::CLOSE_DESCRIPTORS, 'child', ...$command];
    }
}
