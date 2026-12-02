<?php

declare(strict_types=1);

namespace App\Tests\Functional\Transcode;

use App\Scheduler\Domain\Service\SchedulerRegistry;
use App\Session\Application\Port\PlaybackClientPresenceInterface;
use App\Session\Infrastructure\Doctrine\PlaybackClientPresence;
use App\Transcode\Application\Command\CleanupOrphanedJobsCommand;
use App\Transcode\Application\Command\ExpireStaleTranscodeSessionsCommand;
use App\Transcode\Application\CommandHandler\ExpireStaleTranscodeSessionsHandler;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class StaleSessionExpiryWiringTest extends KernelTestCase
{
    public function testTheCompiledContainerWiresTheExpiryAndTheSchedulerAcceptsBothSeededCommands(): void
    {
        self::bootKernel();
        $container = self::getContainer();

        self::assertInstanceOf(PlaybackClientPresence::class, $container->get(PlaybackClientPresenceInterface::class));
        self::assertInstanceOf(ExpireStaleTranscodeSessionsHandler::class, $container->get(ExpireStaleTranscodeSessionsHandler::class));
        $registry = $container->get(SchedulerRegistry::class);
        self::assertInstanceOf(SchedulerRegistry::class, $registry);
        // The install seeds both as messenger jobs; InitialSchemaMigrationTest checks the seeds.
        self::assertTrue($registry->isMessengerCommandAllowed(ExpireStaleTranscodeSessionsCommand::class));
        self::assertTrue($registry->isMessengerCommandAllowed(CleanupOrphanedJobsCommand::class));
    }
}
