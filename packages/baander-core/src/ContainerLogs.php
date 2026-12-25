<?php

declare(strict_types=1);

namespace Baander\Core;

/**
 * Docker's local log driver with five files of 50 MB, so each container's output stays bounded
 * on the host. It is not a container limit: it bounds the daemon's log files.
 */
final class ContainerLogs
{
    public const string DRIVER = 'local';
    public const array OPTIONS = ['max-size' => '50m', 'max-file' => '5'];

    /** @return array{driver:string,options:array<string,string>} A Compose service's `logging`. */
    public static function compose(): array
    {
        return ['driver' => self::DRIVER, 'options' => self::OPTIONS];
    }

    /** @return list<string> The same limits as options of `docker container create`. */
    public static function createArguments(): array
    {
        $arguments = ['--log-driver', self::DRIVER];
        foreach (self::OPTIONS as $option => $value) {
            array_push($arguments, '--log-opt', $option . '=' . $value);
        }

        return $arguments;
    }
}
