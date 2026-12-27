<?php

declare(strict_types=1);

return [
    'source' => 'deploy/preset/README.md',
    'title' => 'Deployment preset',
    'description' => 'Start Bånder from a deployment preset: one JSON configuration sizes and runs the gateway, web server, PostgreSQL, Redis and the worker pair.',
    'opening' => 'This guide runs Bånder from a deployment preset: one JSON configuration and the <code>deploy/preset/deploy.sh</code> command start a gateway, web server, PostgreSQL, a connection pooler, Redis and the managed worker pair. It is written for operators. The table at the end compares the size settings of the fourteen example presets.',
];
