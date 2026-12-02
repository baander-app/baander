<?php

declare(strict_types=1);
require __DIR__ . '/bootstrap.php';
use Baander\RegistryTests\{Runtime,ClusterContract,TlsTool};

Runtime::main(static function (): void {
    $args = Runtime::arguments(['rqlited', 'server', 'nodes'], ['diagnostics' => null, 'openssl' => null]);
    ClusterContract::run(
        $args['rqlited'],
        $args['server'],
        (int) $args['nodes'],
        TlsTool::required($args['openssl']),
        $args['diagnostics'],
    );
});
