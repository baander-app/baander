<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Activity\Application\Port\ActivityPortInterface;
use App\Catalog\Infrastructure\Doctrine\Entity\AlbumEntity;
use App\Catalog\Infrastructure\Doctrine\Entity\GenreEntity;
use App\Catalog\Infrastructure\Doctrine\Entity\GenreSongEntity;
use App\Catalog\Infrastructure\Doctrine\Entity\SongEntity;
use App\Library\Infrastructure\Doctrine\Entity\LibraryEntity;
use App\Recommendation\Application\Command\ExecuteRecommendationJobCommand;
use App\Recommendation\Application\Command\GenerateRecommendationsCommand;
use App\Recommendation\Application\Command\SaveRecommendationCommand;
use App\Recommendation\Application\CommandHandler\GenerateRecommendationsHandler;
use App\Recommendation\Application\DTO\RecommendationGenerationResult;
use App\Recommendation\Application\Port\ComparedSongsInterface;
use App\Recommendation\Application\Port\RecommendationJobPortInterface;
use App\Recommendation\Application\Settings\RecommendationSettingDefinitions;
use App\Recommendation\Domain\Service\CollaborativeFilteringCalculator;
use App\Scheduler\Application\CommandHandler\ExecuteScheduledJobHandler;
use App\Scheduler\Application\DTO\SchedulerOccurrence;
use App\Scheduler\Application\Port\ScheduledJobPortInterface;
use App\Scheduler\Domain\Service\SchedulerRegistry;
use App\Scheduler\Domain\ValueObject\JobType;
use App\Shared\Application\Port\SystemSettingsPortInterface;
use App\Shared\Application\Port\SystemSettingStoreInterface;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use Doctrine\DBAL\ArrayParameterType;
use DoctrineMigrations\Version20261223210000;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

require_once dirname(__DIR__, 2) . '/migrations/Version20261223210000.php';

/**
 * The daily recommendation schedule runs through the scheduler's occurrence path, and
 * generation runs overlap, on the fully migrated disposable PostgreSQL inside one
 * rolled-back transaction.
 */
final class RecommendationScheduleTest extends TestCase
{
    use OwnershipPersistenceHarness;

    private const array GENERATION = Version20261223210000::SCHEDULED_JOBS['generate-recommendations'];

    public function testFreshInstallHasTheDailyGenerationJob(): void
    {
        self::assertSame([
            'name' => 'Generate recommendations',
            'expression' => '0 4 * * *',
            'job_type' => 'messenger',
            'command' => self::GENERATION['command'],
            'status' => 'active',
            'parameters' => '{"mode":"incremental","automatic":true}',
            'evaluated_through' => null,
            'next_run_is_a_0400_utc' => true,
        ], $this->scheduledGeneration());

        $registry = $this->kernel->getContainer()->get('test.service_container')->get(SchedulerRegistry::class);
        self::assertInstanceOf(SchedulerRegistry::class, $registry);
        self::assertTrue($registry->isMessengerCommandAllowed(self::GENERATION['command']));
        self::assertSame(
            ['mode' => 'string', 'automatic' => 'bool'],
            array_map(
                static fn (array $definition): string => $definition['type'],
                $registry->getMessengerParameterSchema(self::GENERATION['command']),
            ),
        );

        $publicId = $this->manager->getConnection()->fetchOne(
            'SELECT public_id FROM scheduled_jobs WHERE id = ?',
            [self::GENERATION['id']],
        );
        self::assertIsString($publicId);
        self::assertSame($publicId, PublicId::fromString($publicId)->toString());
        self::assertNotSame(self::GENERATION['id'], $publicId);
    }

    public function testScheduledOccurrenceGeneratesWhileTheToggleIsOn(): void
    {
        $songs = $this->createSongs();
        $this->setAutoGenerate(true);

        $this->runScheduledOccurrence();
        self::assertSame(0, $this->recommendationsFrom($songs));
        $container = $this->kernel->getContainer()->get('test.service_container');
        $transport = $container->get('messenger.transport.async');
        self::assertInstanceOf(InMemoryTransport::class, $transport);
        $bus = $container->get(MessageBusInterface::class);
        foreach ($transport->getSent() as $envelope) {
            if ($envelope->getMessage() instanceof ExecuteRecommendationJobCommand) {
                $bus->dispatch($envelope->with(new ReceivedStamp('async')));
            }
        }

        self::assertGreaterThan(0, $this->recommendationsFrom($songs));
        self::assertSame('dispatched', $this->lastResult());
    }

    public function testScheduledOccurrenceSkipsWhileTheToggleIsOffAndTheCliStillGenerates(): void
    {
        $songs = $this->createSongs();
        $this->setAutoGenerate(false);

        $this->runScheduledOccurrence();

        self::assertSame(0, $this->recommendationsFrom($songs));
        self::assertSame(GenerateRecommendationsHandler::SKIPPED_AUTO_GENERATE_OFF, $this->lastResult());

        $console = new Application($this->kernel);
        $tester = new CommandTester($console->find('app:recommendation:generate'));
        self::assertSame(Command::SUCCESS, $tester->execute([]));
        self::assertGreaterThan(0, $this->recommendationsFrom($songs));
    }

    /**
     * The second run starts after the first run cleared the first song's rows and ends before the
     * first run writes them anew, so they are stored already.
     */
    public function testOverlappingRunsBothComplete(): void
    {
        $songs = $this->createSongs();
        $container = $this->kernel->getContainer()->get('test.service_container');
        $bus = $container->get(MessageBusInterface::class);
        self::assertInstanceOf(MessageBusInterface::class, $bus);
        $overlapping = new class ($bus) implements MessageBusInterface {
            public mixed $second = null;

            public function __construct(private readonly MessageBusInterface $bus)
            {
            }

            public function dispatch(object $message, array $stamps = []): Envelope
            {
                if ($message instanceof SaveRecommendationCommand && $this->second === null) {
                    $this->second = $this->bus
                        ->dispatch(new GenerateRecommendationsCommand(foreground: true))
                        ->last(HandledStamp::class)
                        ?->getResult();
                }

                return $this->bus->dispatch($message, $stamps);
            }
        };
        $firstRun = new GenerateRecommendationsHandler(
            $overlapping,
            $container->get(ComparedSongsInterface::class),
            $container->get(ActivityPortInterface::class),
            new CollaborativeFilteringCalculator(),
            $container->get(RecommendationJobPortInterface::class),
            $container->get(SystemSettingsPortInterface::class),
            new NullLogger(),
        );

        $first = $firstRun(new GenerateRecommendationsCommand(foreground: true));

        self::assertInstanceOf(RecommendationGenerationResult::class, $first);
        self::assertInstanceOf(RecommendationGenerationResult::class, $overlapping->second);
        self::assertSame(['completed', 'completed'], [$first->status, $overlapping->second->status]);
        // The first run could not store the first song's row again, and stored the second song's.
        self::assertSame(['collaborative' => 0, 'content' => 0, 'genre' => 1], $first->counts);
        self::assertSame(2, $this->recommendationsFrom($songs));
    }

    /** @return list<string> IDs of two songs of one genre */
    private function createSongs(): array
    {
        $suffix = bin2hex(random_bytes(4));
        $library = new LibraryEntity('Scheduled recommendations', 'scheduled-recommendations-' . $suffix, '/scheduled-recommendations-' . $suffix, 'music', 'local');
        $album = new AlbumEntity(new PublicId(), $library, 'Daily', 'album');
        $first = new SongEntity(new PublicId(), $album, 'Morning', '/scheduled-recommendations-' . $suffix . '/morning.flac', 1, 'audio/flac');
        $second = new SongEntity(new PublicId(), $album, 'Evening', '/scheduled-recommendations-' . $suffix . '/evening.flac', 1, 'audio/flac');
        $genre = new GenreEntity('Daily ' . $suffix, 'daily-' . $suffix);
        foreach ([$library, $album, $first, $second, $genre, new GenreSongEntity($genre, $first), new GenreSongEntity($genre, $second)] as $entity) {
            $this->manager->persist($entity);
        }
        $this->manager->flush();
        $this->manager->clear();

        return [$first->getId()->toString(), $second->getId()->toString()];
    }

    private function setAutoGenerate(bool $on): void
    {
        $store = $this->kernel->getContainer()->get('test.service_container')->get(SystemSettingStoreInterface::class);
        self::assertInstanceOf(SystemSettingStoreInterface::class, $store);
        $store->save([RecommendationSettingDefinitions::AUTO_GENERATE => $on]);
    }

    /** The scheduler worker's path for one due minute of the seeded job. */
    private function runScheduledOccurrence(): void
    {
        $container = $this->kernel->getContainer()->get('test.service_container');
        $jobs = $container->get(ScheduledJobPortInterface::class);
        $handler = $container->get(ExecuteScheduledJobHandler::class);
        self::assertInstanceOf(ScheduledJobPortInterface::class, $jobs);
        self::assertInstanceOf(ExecuteScheduledJobHandler::class, $handler);

        $job = $jobs->getById(Uuid::fromString(self::GENERATION['id']));
        self::assertNotNull($job);
        $handler->executeOccurrence(new SchedulerOccurrence(
            Uuid::generate(),
            $job->getId(),
            new \DateTimeImmutable('2026-10-08T04:00:00Z'),
            JobType::Messenger,
            $job->getCommand(),
            $job->getParameters(),
            jobPublicId: $job->getPublicId(),
        ));
    }

    /** @param list<string> $songIds */
    private function recommendationsFrom(array $songIds): int
    {
        return (int) $this->manager->getConnection()->fetchOne(
            "SELECT count(*) FROM recommendations WHERE source_type = 'song' AND source_id IN (?)",
            [$songIds],
            [ArrayParameterType::STRING],
        );
    }

    private function lastResult(): ?string
    {
        $result = $this->manager->getConnection()->fetchOne(
            'SELECT last_result FROM scheduled_jobs WHERE id = ?',
            [self::GENERATION['id']],
        );

        return $result === null ? null : (string) $result;
    }

    /** @return array<string, mixed>|false */
    private function scheduledGeneration(): array|false
    {
        return $this->manager->getConnection()->fetchAssociative(
            <<<'SQL'
                SELECT name, expression, job_type, command, status, parameters::text AS parameters, evaluated_through,
                       next_run_at > clock_timestamp() - INTERVAL '1 day'
                           AND to_char(next_run_at AT TIME ZONE 'UTC', 'HH24:MI:SS') = '04:00:00' AS next_run_is_a_0400_utc
                FROM scheduled_jobs WHERE id = ?
                SQL,
            [self::GENERATION['id']],
        );
    }
}
