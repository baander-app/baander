<?php

declare(strict_types=1);

use Baander\DevCi\Suites\Command;

require dirname(__DIR__, 5) . '/scripts/bootstrap.php';

// The suite command over a fixture catalog, in a process of its own: command.php CATALOG ARGUMENTS...
$argv = $_SERVER['argv'];
exit(new Command(dirname(__DIR__, 5), [], getenv(), $argv[1])->main(array_slice($argv, 2)));
