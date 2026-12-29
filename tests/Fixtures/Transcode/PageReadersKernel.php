<?php

declare(strict_types=1);

namespace App\Tests\Fixtures\Transcode;

use App\Library\Application\Port\LibraryAccessPortInterface;
use App\Library\Domain\Repository\LibraryRepositoryInterface;
use App\Reading\Domain\Repository\PublicationRepositoryInterface;
use App\Tests\Fixtures\Auth\ProductionOAuthKernel;
use App\Transcode\Infrastructure\Storage\PagePictureFiles;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Container\CoWrapper;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/** The production OAuth kernel with what a test needs to set up an issue and to let requests for its pages overlap. */
final class PageReadersKernel extends ProductionOAuthKernel
{
    protected function build(ContainerBuilder $container): void
    {
        parent::build($container);
        foreach ([CoWrapper::class, PagePictureFiles::class, LibraryRepositoryInterface::class, LibraryAccessPortInterface::class, PublicationRepositoryInterface::class] as $service) {
            $container->setAlias('test.' . $service, $service)->setPublic(true);
        }
    }
}
