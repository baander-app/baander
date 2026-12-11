<?php

declare(strict_types=1);

namespace Baander\Core;

/**
 * A process role that loads less PHP than the image's default configuration. The image build
 * writes one ini per role from `docker/php/roles.php` into DIRECTORY; the role's processes
 * start with `php -n -c <ini>`, so they read that file and no scanned directory. When the file
 * is missing, as in an image built before its role existed, PHP starts with no ini at all and
 * reports nothing: the process fails later on a missing extension. The build therefore gates
 * every role ini.
 */
enum PhpRole: string
{
    public const string DIRECTORY = '/usr/local/etc/php/roles';

    case LogAgent = 'log-agent';
    case WorkerSupervisor = 'worker-supervisor';
    case NativeManager = 'native-manager';
    case Autoscaler = 'autoscaler';
    case LeaseAgent = 'lease-agent';

    public function ini(): string
    {
        return self::DIRECTORY . '/' . $this->value . '.ini';
    }

    /** @return list<string> The PHP options that go before the role's script. */
    public function arguments(): array
    {
        return ['-n', '-c', $this->ini()];
    }
}
