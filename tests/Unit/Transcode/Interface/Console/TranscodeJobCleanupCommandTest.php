<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transcode\Interface\Console;

use App\Session\Application\Port\PlaybackClientPresenceInterface;
use App\Shared\Application\Port\TransactionPortInterface;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Interface\Console\AdminCommandSupport;
use App\Transcode\Application\Command\CleanupOrphanedJobsCommand;
use App\Transcode\Application\CommandHandler\CleanupOrphanedJobsHandler;
use App\Transcode\Application\Exception\TranscodeCleanupIncompleteException;
use App\Transcode\Application\Port\TranscodeExecutionOwnershipPort;
use App\Transcode\Application\Port\TranscodeJobPortInterface;
use App\Transcode\Application\Port\TranscodeSessionPortInterface;
use App\Transcode\Application\Service\StaleTranscodeSessionExpiry;
use App\Transcode\Application\Service\TranscodeSessionControl;
use App\Transcode\Domain\Model\TranscodeSession;
use App\Transcode\Domain\Repository\TranscodeSessionRepositoryInterface;
use App\Transcode\Domain\ValueObject\AudioProfile;
use App\Transcode\Interface\Console\TranscodeJobCleanupCommand;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Psr\Log\LogLevel;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Messenger\Handler\HandlersLocator;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\Middleware\HandleMessageMiddleware;

final class TranscodeJobCleanupCommandTest extends TestCase
{
    public function testJsonIsTheDataTheCleanupEndpointReturns(): void
    {
        $jobs = $this->createStub(TranscodeJobPortInterface::class);
        $jobs->method('cleanupOrphanedJobs')->willReturn(3);
        $support = new AdminCommandSupport(new MessageBus([new HandleMessageMiddleware(new HandlersLocator([
            CleanupOrphanedJobsCommand::class => [new CleanupOrphanedJobsHandler($jobs, $this->staleSessions(2), new NullLogger())],
        ]))]));

        $tester = new CommandTester(new TranscodeJobCleanupCommand($support));

        self::assertSame(Command::SUCCESS, $tester->execute(['--json' => true]));
        self::assertSame(['expired' => 2, 'cleaned' => 3], json_decode($tester->getDisplay(), true, flags: JSON_THROW_ON_ERROR));
    }

    public function testTextReportsExpiredSessionsAndRemovedJobs(): void
    {
        $jobs = $this->createStub(TranscodeJobPortInterface::class);
        $jobs->method('cleanupOrphanedJobs')->willReturn(0);
        $support = new AdminCommandSupport(new MessageBus([new HandleMessageMiddleware(new HandlersLocator([
            CleanupOrphanedJobsCommand::class => [new CleanupOrphanedJobsHandler($jobs, $this->staleSessions(8), new NullLogger())],
        ]))]));

        $tester = new CommandTester(new TranscodeJobCleanupCommand($support));

        self::assertSame(Command::SUCCESS, $tester->execute([]));
        self::assertStringContainsString('Expired 8 stale transcode sessions and removed 0 orphaned transcode jobs.', $tester->getDisplay());
    }

    public function testAFailedCleanupStepIsAnErrorOnTheConsoleAndInTheLog(): void
    {
        $failure = new \RuntimeException('The job could not be removed.');
        $jobs = $this->createStub(TranscodeJobPortInterface::class);
        $jobs->method('cleanupOrphanedJobs')->willThrowException($failure);
        $logger = new class extends AbstractLogger {
            /** @var list<array{level: mixed, message: string, context: array<mixed>}> */
            public array $records = [];

            public function log($level, \Stringable|string $message, array $context = []): void
            {
                $this->records[] = ['level' => $level, 'message' => (string) $message, 'context' => $context];
            }
        };
        $support = new AdminCommandSupport(new MessageBus([new HandleMessageMiddleware(new HandlersLocator([
            CleanupOrphanedJobsCommand::class => [new CleanupOrphanedJobsHandler($jobs, $this->staleSessions(3), $logger)],
        ]))]));

        $tester = new CommandTester(new TranscodeJobCleanupCommand($support));

        self::assertSame(Command::FAILURE, $tester->execute(['--json' => true], ['capture_stderr_separately' => true]));
        self::assertSame('', $tester->getDisplay(), 'A failed run prints no result.');
        self::assertStringContainsString('The job could not be removed.', $tester->getErrorOutput());
        // The sessions expired before the failure stay expired; the log says how many and why the run failed.
        self::assertCount(1, $logger->records);
        self::assertSame(LogLevel::ERROR, $logger->records[0]['level']);
        self::assertSame(3, $logger->records[0]['context']['expired']);
        self::assertSame($failure, $logger->records[0]['context']['exception']);
    }

    public function testACleanupThatLeftJobsBehindFailsWithItsCountsOnTheConsoleAndInTheLog(): void
    {
        $jobs = $this->createStub(TranscodeJobPortInterface::class);
        $jobs->method('cleanupOrphanedJobs')->willThrowException(new TranscodeCleanupIncompleteException(6, 2));
        $logger = new class extends AbstractLogger {
            /** @var list<array<mixed>> */
            public array $contexts = [];

            public function log($level, \Stringable|string $message, array $context = []): void
            {
                $this->contexts[] = $context;
            }
        };
        $support = new AdminCommandSupport(new MessageBus([new HandleMessageMiddleware(new HandlersLocator([
            CleanupOrphanedJobsCommand::class => [new CleanupOrphanedJobsHandler($jobs, $this->staleSessions(4), $logger)],
        ]))]));

        $tester = new CommandTester(new TranscodeJobCleanupCommand($support));

        self::assertSame(Command::FAILURE, $tester->execute([], ['capture_stderr_separately' => true]));
        self::assertSame('', $tester->getDisplay(), 'A run that left jobs behind prints no success line.');
        $error = preg_replace('/\s+/', ' ', $tester->getErrorOutput());
        self::assertStringContainsString('removed 6 orphaned jobs and could not remove 2', (string) $error);
        self::assertCount(1, $logger->contexts);
        self::assertSame(['expired' => 4, 'cleaned' => 6, 'failed' => 2], array_diff_key($logger->contexts[0], ['exception' => true]));
        // The failure the run ends with carries the expiry's count too, for an entry point that reports all three.
        self::assertInstanceOf(TranscodeCleanupIncompleteException::class, $logger->contexts[0]['exception']);
        self::assertSame([4, 6, 2], [$logger->contexts[0]['exception']->expired, $logger->contexts[0]['exception']->removed, $logger->contexts[0]['exception']->failed]);
    }

    /** An expiry over $count abandoned sessions, each without an execution of its own. */
    private function staleSessions(int $count): StaleTranscodeSessionExpiry
    {
        $now = new \DateTimeImmutable('2026-11-10 12:00:00+00');
        $stale = [];
        for ($index = 0; $index < $count; $index++) {
            $session = TranscodeSession::create(Uuid::generate(), Uuid::generate(), Uuid::generate(), AudioProfile::streamingStereo());
            $session->getState()->updatedAt = $now->modify('-2 days');
            $stale[$session->getId()->toString()] = $session;
        }
        $sessions = $this->createStub(TranscodeSessionPortInterface::class);
        $sessions->method('findActive')->willReturn(array_values($stale));
        $repository = $this->createStub(TranscodeSessionRepositoryInterface::class);
        $repository->method('findByUuid')->willReturnCallback(static fn (Uuid $id): ?TranscodeSession => $stale[$id->toString()] ?? null);
        $transaction = $this->createStub(TransactionPortInterface::class);
        $transaction->method('run')->willReturnCallback(static fn (callable $operation): mixed => $operation());
        $jobs = $this->createStub(TranscodeJobPortInterface::class);
        $control = new TranscodeSessionControl($repository, $this->createStub(TranscodeExecutionOwnershipPort::class), $jobs, $transaction);

        return new StaleTranscodeSessionExpiry($sessions, $control, new MockClock($now), new NullLogger(), $jobs, $this->createStub(PlaybackClientPresenceInterface::class));
    }
}
