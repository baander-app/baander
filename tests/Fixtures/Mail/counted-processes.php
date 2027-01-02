<?php

declare(strict_types=1);

/* Counts the processes that MailProcessTransport starts: PHP looks for its functions in the caller's namespace first. */

namespace App\Shared\Infrastructure\Mail;

$GLOBALS['mailProcesses'] = 0;

/**
 * @param list<string> $command
 * @param array<int, list<string>> $descriptors
 * @param array<int, resource>|null $pipes
 * @return resource|false
 */
function proc_open(array $command, array $descriptors, ?array &$pipes)
{
    ++$GLOBALS['mailProcesses'];

    return \proc_open($command, $descriptors, $pipes);
}
