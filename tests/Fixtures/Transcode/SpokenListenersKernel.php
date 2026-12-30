<?php

declare(strict_types=1);

namespace App\Tests\Fixtures\Transcode;

use App\Library\Application\Port\LibraryAccessPortInterface;
use App\Library\Domain\Repository\LibraryRepositoryInterface;
use App\Media\Application\DTO\SpokenItem;
use App\Media\Application\Port\SpokenItemsInterface;
use App\Shared\Application\Port\SystemSettingStoreInterface;
use App\Tests\Fixtures\Auth\ProductionOAuthKernel;
use App\Tests\Fixtures\Media\InMemorySpokenItems;
use App\Transcode\Application\Port\AudioRenditionPortInterface;
use App\Transcode\Application\Port\StreamAuthPortInterface;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Container\CoWrapper;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;

/** The production OAuth kernel with one book, which the test left in the kernel's directory, and what lets requests for its files overlap. */
final class SpokenListenersKernel extends ProductionOAuthKernel implements CompilerPassInterface
{
    public function __construct(private readonly string $files, string $databaseUrl)
    {
        parent::__construct($files, $databaseUrl);
    }

    public static function leaveBook(string $directory, SpokenItem $book): void
    {
        file_put_contents($directory . '/book', serialize($book));
    }

    public static function book(string $directory): SpokenItem
    {
        return unserialize((string) file_get_contents($directory . '/book'));
    }

    protected function build(ContainerBuilder $container): void
    {
        parent::build($container);
        $container->register('test.book', SpokenItem::class)->setFactory([self::class, 'book'])->setArguments([$this->files]);
        $container->register(InMemorySpokenItems::class)->setArguments([new Reference('test.book')]);
        $container->register(ConversionsTurnedOn::class);
        foreach ([CoWrapper::class, AudioRenditionPortInterface::class, StreamAuthPortInterface::class, LibraryRepositoryInterface::class, LibraryAccessPortInterface::class] as $service) {
            $container->setAlias('test.' . $service, $service)->setPublic(true);
        }
    }

    public function process(ContainerBuilder $container): void
    {
        $container->setAlias(SpokenItemsInterface::class, InMemorySpokenItems::class);
        $container->setAlias(SystemSettingStoreInterface::class, ConversionsTurnedOn::class);
    }
}
