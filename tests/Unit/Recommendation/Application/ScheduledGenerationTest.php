<?php

declare(strict_types=1);

namespace App\Tests\Unit\Recommendation\Application;

use App\Activity\Application\Port\ActivityPortInterface;
use App\Recommendation\Application\Command\ExecuteRecommendationJobCommand;
use App\Recommendation\Application\Command\GenerateRecommendationsCommand;
use App\Recommendation\Application\CommandHandler\GenerateRecommendationsHandler;
use App\Recommendation\Application\DTO\RecommendationGenerationResult;
use App\Recommendation\Application\Port\RecommendationJobPortInterface;
use App\Recommendation\Application\Settings\RecommendationSettingDefinitions;
use App\Recommendation\Domain\Service\CollaborativeFilteringCalculator;
use App\Scheduler\Domain\Model\SchedulableCommandInterface;
use App\Shared\Application\Exception\InvalidInputException;
use App\Shared\Application\Port\SystemSettingsPortInterface;
use App\Recommendation\Application\Port\ComparedSongsInterface;
use App\Tests\Unit\Recommendation\ComparedSongsInMemory;
use App\Tests\Unit\Recommendation\InMemoryRecommendationJobs;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Psr\Log\NullLogger;
use Symfony\Component\Messenger\Handler\HandlersLocator;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Middleware\HandleMessageMiddleware;

/**
 * The daily scheduler job builds the command with automatic: true; only that run reads
 * recommendations.auto_generate. The CLI and admin action build it without the flag.
 */
final class ScheduledGenerationTest extends TestCase
{
    private InfoLineLogger $logger;

    public function testCommandIsSchedulableWithModeAndAutomaticParameters(): void
    {
        self::assertContains(SchedulableCommandInterface::class, class_implements(GenerateRecommendationsCommand::class));
        self::assertSame(
            [
                'mode' => ['type' => 'string', 'required' => false, 'default' => 'full'],
                'automatic' => ['type' => 'bool', 'required' => false, 'default' => false],
            ],
            array_map(
                static fn (array $definition): array => array_diff_key($definition, ['description' => true]),
                GenerateRecommendationsCommand::schedulerParameters(),
            ),
        );

        // The scheduler spreads the stored job parameters into the constructor by name.
        $scheduled = new GenerateRecommendationsCommand(...['mode' => 'full', 'automatic' => true]);
        self::assertTrue($scheduled->isAutomatic());
        self::assertTrue($scheduled->isFull());

        // The registry instantiates schedulable commands through the container, without arguments.
        $default = new GenerateRecommendationsCommand();
        self::assertFalse($default->isAutomatic());
        self::assertTrue($default->isFull());
    }

    public function testScheduledRunWithTheToggleOffRecordsASkipAndGeneratesNothing(): void
    {
        $songs = $this->unreadSongs();
        $jobs = $this->createMock(RecommendationJobPortInterface::class);
        $jobs->expects(self::never())->method('create');

        $result = $this->handler($songs, $this->settings(false), $jobs)(
            new GenerateRecommendationsCommand(mode: GenerateRecommendationsCommand::MODE_FULL, automatic: true, foreground: true),
        );

        self::assertSame(GenerateRecommendationsHandler::SKIPPED_AUTO_GENERATE_OFF, $result);
        self::assertCount(1, $this->logger->infoLines);
        self::assertStringContainsString(RecommendationSettingDefinitions::AUTO_GENERATE, $this->logger->infoLines[0]);
    }

    public function testScheduledRunWithTheToggleOnGenerates(): void
    {
        $songs = new ComparedSongsInMemory();

        $result = $this->handler($songs, $this->settings(true))(
            new GenerateRecommendationsCommand(mode: GenerateRecommendationsCommand::MODE_FULL, automatic: true, foreground: true),
        );

        self::assertInstanceOf(RecommendationGenerationResult::class, $result);
        self::assertSame('completed', $result->status);
        self::assertSame(['collaborative' => 0, 'content' => 0, 'genre' => 0], $result->counts);
        self::assertSame([], $this->logger->infoLines);
    }

    public function testManualRunGeneratesWithoutReadingTheToggle(): void
    {
        $songs = new ComparedSongsInMemory();
        $settings = $this->createMock(SystemSettingsPortInterface::class);
        $settings->expects(self::never())->method('get');

        $result = $this->handler($songs, $settings)(new GenerateRecommendationsCommand(mode: GenerateRecommendationsCommand::MODE_FULL, foreground: true));

        self::assertInstanceOf(RecommendationGenerationResult::class, $result);
        self::assertSame(['collaborative' => 0, 'content' => 0, 'genre' => 0], $result->counts);
    }

    public function testUnknownModeIsRejectedInsteadOfRunningIncrementally(): void
    {
        $songs = $this->unreadSongs();

        $this->expectException(InvalidInputException::class);
        $this->handler($songs, $this->createStub(SystemSettingsPortInterface::class))(new GenerateRecommendationsCommand(mode: 'Full', automatic: true, foreground: true));
    }

    public function testAdmissionQueuesOnlyTheJobIdentifierWithoutReadingSongs(): void
    {
        $songs = $this->unreadSongs();
        $jobs = new InMemoryRecommendationJobs();
        $queued = [];
        $bus = new MessageBus([
            new HandleMessageMiddleware(
                new HandlersLocator([
                    ExecuteRecommendationJobCommand::class => [
                        static function ($command) use (&$queued): void { $queued[] = $command; },
                    ],
                ]),
            ),
        ]);
        $handler = $this->handler($songs, $this->createStub(SystemSettingsPortInterface::class), $jobs, $bus);
        $result = $handler(new GenerateRecommendationsCommand());

        self::assertSame('pending', $result->status);
        self::assertSame('async', $result->execution);
        self::assertCount(1, $queued);
        $properties = get_object_vars($queued[0]);
        self::assertSame(['jobId'], array_keys($properties));
        self::assertSame($result->jobId, $queued[0]->jobId->toString());
    }

    public function testFailedEnqueueFailsTheJobAndNeverRunsComputationLocally(): void
    {
        $songs = $this->unreadSongs();
        $jobs = new InMemoryRecommendationJobs();
        $bus = $this->createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willThrowException(new \RuntimeException('queue unavailable'));
        $handler = $this->handler($songs, $this->createStub(SystemSettingsPortInterface::class), $jobs, $bus);
        try {
            $handler(new GenerateRecommendationsCommand());
            self::fail('Admission must report a failed enqueue.');
        } catch (\RuntimeException $failure) {
            self::assertSame('queue unavailable', $failure->getMessage());
        }
        self::assertSame('failed', array_values($jobs->jobs)[0]->getStatus()->value);
    }

    private function unreadSongs(): ComparedSongsInterface
    {
        $songs = $this->createMock(ComparedSongsInterface::class);
        $songs->expects(self::never())->method(self::anything());

        return $songs;
    }

    private function settings(bool $autoGenerate): SystemSettingsPortInterface
    {
        $settings = $this->createMock(SystemSettingsPortInterface::class);
        $settings->expects(self::once())->method('get')->with(RecommendationSettingDefinitions::AUTO_GENERATE)->willReturn($autoGenerate);

        return $settings;
    }

    private function handler(
        ComparedSongsInterface $songs,
        SystemSettingsPortInterface $settings,
        ?RecommendationJobPortInterface $jobs = null,
        ?MessageBusInterface $bus = null,
    ): GenerateRecommendationsHandler {
        $this->logger = new InfoLineLogger();

        $activity = $this->createStub(ActivityPortInterface::class);
        $activity->method('getAllListeningHistories')->willReturn([]);

        return new GenerateRecommendationsHandler(
            $bus ?? new MessageBus(),
            $songs,
            $activity,
            new CollaborativeFilteringCalculator(),
            $jobs ?? new InMemoryRecommendationJobs(),
            $settings,
            $this->logger,
        );
    }
}

final class InfoLineLogger extends AbstractLogger
{
    /** @var list<string> */
    public array $infoLines = [];

    /** @param mixed[] $context */
    public function log(mixed $level, \Stringable|string $message, array $context = []): void
    {
        if ($level === 'info') {
            $this->infoLines[] = (string) $message;
        }
    }
}
