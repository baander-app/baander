<?php

declare(strict_types=1);

namespace App\Tests\Fixtures\Shared;

use App\Shared\Application\Port\TransactionPortInterface;
use App\Tests\Fixtures\Auth\AccessTokenTestKey;
use App\Tests\Fixtures\Auth\GrantPathOAuthKernel;
use Baander\HttpClient\PublicDownload;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\Filesystem\Filesystem;

/**
 * The production kernel with a database session of its own, in the place of a worker or of another web worker. A test
 * runs its services in the test's process, and looks around while one of their transactions is open.
 */
final class JobKernel extends GrantPathOAuthKernel
{
    /** @param list<class-string> $services what the tests of the directory take from it */
    public function __construct(string $directory, string $databaseUrl, private readonly array $services)
    {
        parent::__construct($directory, $databaseUrl);
    }

    /** @param list<class-string> $services */
    public static function start(string $directory, array $services): self
    {
        if (!is_dir($directory)) {
            new Filesystem()->mkdir($directory, 0700);
            AccessTokenTestKey::create($directory);
        }
        $kernel = new self($directory, (string) getenv('OUTBOX_TEST_DATABASE_URL'), $services);
        $kernel->boot();

        return $kernel;
    }

    /**
     * @template T of object
     * @param class-string<T> $service
     * @return T
     */
    public function service(string $service): object
    {
        $found = $this->getContainer()->get('job.' . $service);

        return $found instanceof $service ? $found : throw new \LogicException("The kernel does not expose {$service}.");
    }

    /** @param (\Closure(): void)|null $look called in each transaction that wrote or locked something, before its commit */
    public function beforeCommit(?\Closure $look): void
    {
        $this->service(HeldTransaction::class)->look = $look;
    }

    /** @param (\Closure(): void)|null $look called after each transaction, when the job holds nothing */
    public function afterCommit(?\Closure $look): void
    {
        $this->service(HeldTransaction::class)->between = $look;
    }

    public function connection(): Connection
    {
        $manager = $this->getContainer()->get('oauth.acceptance.entity_manager');

        return $manager instanceof EntityManagerInterface ? $manager->getConnection() : throw new \LogicException('The kernel does not expose its entity manager.');
    }

    protected function build(ContainerBuilder $container): void
    {
        parent::build($container);
        $container->setDefinition(HeldTransaction::class, new Definition(HeldTransaction::class))
            ->setDecoratedService(TransactionPortInterface::class)
            ->setArguments([new Reference(HeldTransaction::class . '.inner'), new Reference(EntityManagerInterface::class)]);
        foreach ([HeldTransaction::class, ...$this->services] as $service) {
            $container->setAlias('job.' . $service, $service)->setPublic(true);
        }
        $container->addCompilerPass(new class implements CompilerPassInterface {
            public function process(ContainerBuilder $container): void
            {
                // So that a test can put a publisher in the place of the network.
                $container->getDefinition(PublicDownload::class)->setPublic(true);
            }
        });
    }
}
