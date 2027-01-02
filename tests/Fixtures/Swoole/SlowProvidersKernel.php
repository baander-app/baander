<?php

declare(strict_types=1);

namespace App\Tests\Fixtures\Swoole;

use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/** The kernel of overlapping requests whose HTTP transports reach SlowProviders; what wraps them stays. */
final class SlowProvidersKernel extends OverlappingRequestsKernel
{
    public function getCacheDir(): string
    {
        return parent::getCacheDir() . '-slow-providers';
    }

    protected function build(ContainerBuilder $container): void
    {
        parent::build($container);
        $container->addCompilerPass(new class implements CompilerPassInterface {
            public function process(ContainerBuilder $container): void
            {
                foreach (['baander.provider_curl_client', 'http_client.transport'] as $transport) {
                    $container->setDefinition($transport, new Definition(HttpClientInterface::class)->setFactory([SlowProviders::class, 'transport']));
                }
                $container->setDefinition('baander.provider_dns_resolver', new Definition(\Closure::class)->setFactory([SlowProviders::class, 'addresses']));
            }
        });
    }
}
