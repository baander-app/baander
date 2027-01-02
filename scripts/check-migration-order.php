<?php

declare(strict_types=1);

use Baander\DevCi\Migrations\MigrationOrder;
use Baander\DevCi\Suites\GitHistory;
use Baander\Process\Execution\EngineExecutor;
use Baander\Process\Execution\ExecutionContext;
use Baander\Process\Runtime\Requirements;

require __DIR__ . '/bootstrap.php';

Requirements::check(swoole: false);
$base = $argv[1] ?? 'origin/master';
$root = dirname(__DIR__);
$executor = new EngineExecutor(new ExecutionContext(getenv(), $root));
$status = 0;
try {
    ['latest' => $latest, 'early' => $early] = new MigrationOrder(new GitHistory($executor, $root))->check($base);
    foreach ($early as $version) {
        fwrite(STDERR, sprintf("%s sorts before %s, the latest migration of %s. Rename it to a later version.\n", $version, $latest, $base));
        $status = 1;
    }
} catch (RuntimeException $failure) {
    fwrite(STDERR, $failure->getMessage() . "\n");
    $status = 2;
} finally {
    $executor->close();
}
exit($status);
