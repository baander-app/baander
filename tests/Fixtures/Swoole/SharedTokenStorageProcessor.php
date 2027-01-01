<?php

declare(strict_types=1);

namespace App\Tests\Fixtures\Swoole;

use SwooleBundle\SwooleBundle\Bridge\Symfony\Bundle\DependencyInjection\CompilerPass\StatefulServices\CompileProcessor;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Bundle\DependencyInjection\CompilerPass\StatefulServices\Proxifier;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/** Takes the service that holds the security token out of the pools, so every coroutine gets the same one. */
final class SharedTokenStorageProcessor implements CompileProcessor
{
    public function process(ContainerBuilder $container, Proxifier $proxifier): void
    {
        $container->findDefinition('security.untracked_token_storage')->clearTags();
    }
}
