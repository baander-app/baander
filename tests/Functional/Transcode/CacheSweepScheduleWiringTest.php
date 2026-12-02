<?php

declare(strict_types=1);

namespace App\Tests\Functional\Transcode;

use App\Scheduler\Domain\Service\SchedulerRegistry;
use App\Transcode\Application\Command\SweepTranscodeCacheCommand;
use App\Transcode\Application\CommandHandler\SweepTranscodeCacheHandler;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class CacheSweepScheduleWiringTest extends KernelTestCase
{
    public function testTheSchedulerAcceptsTheSeededSweepAndItsHandlerIsWired(): void
    {
        self::bootKernel();
        $container = self::getContainer();

        self::assertInstanceOf(SweepTranscodeCacheHandler::class, $container->get(SweepTranscodeCacheHandler::class));
        $registry = $container->get(SchedulerRegistry::class);
        self::assertInstanceOf(SchedulerRegistry::class, $registry);
        // The install seeds it as a messenger job with no parameters; InitialSchemaMigrationTest checks the seed.
        self::assertTrue($registry->isMessengerCommandAllowed(SweepTranscodeCacheCommand::class));
        self::assertSame(['ttlHours', 'maxGb'], array_keys($registry->getMessengerParameterSchema(SweepTranscodeCacheCommand::class)));
        self::assertNotSame([], new \ReflectionMethod(SweepTranscodeCacheHandler::class, '__invoke')->getAttributes(AsMessageHandler::class));
    }
}
