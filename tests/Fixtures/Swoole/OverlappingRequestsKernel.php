<?php

declare(strict_types=1);

namespace App\Tests\Fixtures\Swoole;

use App\Auth\Application\Port\SubsonicCredentialCipherInterface;
use App\Library\Application\Port\LibraryAccessPortInterface;
use App\Library\Domain\Repository\LibraryRepositoryInterface;
use App\Shared\Infrastructure\Swoole\BackgroundWork;
use App\Tests\Fixtures\Auth\ProductionOAuthKernel;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Bundle\DependencyInjection\ContainerConstants;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Container\CoWrapper;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * The production OAuth kernel for requests that overlap in one process, as in a web worker. On demand it has the
 * defects that the tests of overlapping requests must find: all requests share one token storage and one
 * RememberedMember.
 */
class OverlappingRequestsKernel extends ProductionOAuthKernel
{
    public function __construct(string $directory, string $databaseUrl, private readonly bool $sharesMembers = false)
    {
        parent::__construct($directory, $databaseUrl);
    }

    public function getCacheDir(): string
    {
        return parent::getCacheDir() . ($this->sharesMembers ? '-shared-members' : '');
    }

    protected function build(ContainerBuilder $container): void
    {
        parent::build($container);
        foreach ([CoWrapper::class, LibraryAccessPortInterface::class, LibraryRepositoryInterface::class] as $service) {
            $container->setAlias('test.' . $service, $service)->setPublic(true);
        }
        foreach ([SubsonicCredentialCipherInterface::class, 'router', 'baander.provider_http_transport', 'http_client', BackgroundWork::class] as $service) {
            $container->setAlias('test.' . $service, $service)->setPublic(true);
        }
        $container->register(StatementObserver::class)->addTag('doctrine.middleware');
        if ($this->sharesMembers) {
            $container->register(RememberedMember::class)
                ->setAutowired(true)
                ->addTag('kernel.event_listener', ['event' => KernelEvents::CONTROLLER, 'method' => 'remember']);
            $container->addCompilerPass(new class implements CompilerPassInterface {
                public function process(ContainerBuilder $container): void
                {
                    $name = ContainerConstants::PARAM_COROUTINES_COMPILE_PROCESSORS;
                    // Configured processors run after the bundle's own, which pool the storage.
                    $container->setParameter($name, [...(array) $container->getParameter($name), ['class' => SharedTokenStorageProcessor::class, 'priority' => 0]]);
                }
            });
        }
    }
}
