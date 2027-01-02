<?php

declare(strict_types=1);

use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

// HookFlagsEnvVarProcessor reads Swoole constants, which do not exist without the extension;
// a container built without it runs no server, so it takes none.
return static function (ContainerConfigurator $container): void {
    if (extension_loaded('swoole')) {
        $container->extension('swoole', ['http_server' => ['settings' => ['hook_flags' => '%env(baander_web_hooks:WEB_QUERIES_YIELD)%']]]);
    }
};
