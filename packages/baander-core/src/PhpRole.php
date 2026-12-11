<?php

declare(strict_types=1);

namespace Baander\Core;

/**
 * A process role that loads less PHP than the image's default configuration. The image build
 * writes one ini per role from `docker/php/roles.php` into DIRECTORY; the role's processes
 * start with `php -n -c <ini>`, so they read that file and no scanned directory.
 */
enum PhpRole: string
{
    public const string DIRECTORY = '/usr/local/etc/php/roles';

    case LogAgent = 'log-agent';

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
