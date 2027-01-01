<?php

declare(strict_types=1);

namespace App\Tests\Fixtures\Library;

use App\Shared\Application\Port\DeletionLockInterface;
use App\Shared\Application\Port\TransactionPortInterface;
use App\Shared\Application\Service\DeletionTransaction;
use App\Tests\Fixtures\Auth\PasswordChangeOAuthKernel;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;

/** The production kernel of title-race.php, in which a deletion waits for a lock until the test ends the wait. */
final class TitleRaceKernel extends PasswordChangeOAuthKernel
{
    protected function build(ContainerBuilder $container): void
    {
        parent::build($container);
        $container->register(PatientDeletionLock::class)
            ->setDecoratedService(DeletionLockInterface::class)
            ->setArguments([new Reference(PatientDeletionLock::class . '.inner')]);
        $container->register(SteppedDeletion::class)
            ->setArguments([new Reference(TransactionPortInterface::class), new Reference('doctrine.orm.default_entity_manager')]);
        $container->addCompilerPass(new class implements CompilerPassInterface {
            public function process(ContainerBuilder $container): void
            {
                $container->getDefinition(DeletionTransaction::class)->setArgument('$transaction', new Reference(SteppedDeletion::class));
            }
        });
    }
}
