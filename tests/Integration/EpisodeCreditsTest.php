<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Catalog\Application\Command\RecoverVideoMatchQueueCommand;
use App\Catalog\Application\Message\RefreshVideoMatchMessage;
use App\Catalog\Application\MessageHandler\RecoverVideoMatchQueueHandler;
use App\Catalog\Application\Port\VideoMatchAdminWriteInterface;
use App\Catalog\Application\Port\VideoMatchRefreshStoreInterface;
use App\Catalog\Application\Port\VideoMatchTargetLoaderInterface;
use App\Catalog\Application\Service\VideoMatch\VideoMatchRequester;
use App\Catalog\Domain\Repository\TvCatalogRepositoryInterface;
use App\Catalog\Domain\Repository\VideoMatchStateRepositoryInterface;
use App\Tests\Fixtures\Catalog\SeriesOnDisk;
use App\Tests\Fixtures\Shared\CommittedRows;
use App\Tests\Fixtures\Shared\JobKernel;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Tools\DsnParser;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;

/** The credits of the episodes follow the match of their series in parts, and a worker that breaks off leaves the rest to the recovery. */
final class EpisodeCreditsTest extends TestCase
{
    /** With 30 credits for an episode, a part holds those of two episodes. */
    private const int EPISODES = 6;
    private const int CREDITS = 30;

    private static string $directory;

    private JobKernel $worker;
    private Connection $observer;
    private CommittedRows $committedRows;
    private SeriesOnDisk $series;

    public static function setUpBeforeClass(): void
    {
        self::$directory = sys_get_temp_dir() . '/baander-episode-credits-' . bin2hex(random_bytes(8));
    }

    public static function tearDownAfterClass(): void
    {
        new Filesystem()->remove(self::$directory);
    }

    protected function setUp(): void
    {
        $url = getenv('OUTBOX_TEST_DATABASE_URL');
        if ($url === false || $url === '') {
            self::markTestSkipped('Disposable PostgreSQL and Redis services are required.');
        }
        $this->observer = DriverManager::getConnection(new DsnParser(['postgresql' => 'pdo_pgsql'])->parse($url));
        $this->committedRows = CommittedRows::watch($this->observer);
        $this->worker = JobKernel::start(self::$directory, [...SeriesOnDisk::SERVICES, VideoMatchRefreshStoreInterface::class, VideoMatchRequester::class, VideoMatchAdminWriteInterface::class, TvCatalogRepositoryInterface::class]);
        $this->series = SeriesOnDisk::insert($this->observer);
        for ($number = 1; $number <= self::EPISODES; ++$number) {
            $this->series->episode(sprintf('Matador S01E%02d.mkv', $number), $number);
        }
    }

    protected function tearDown(): void
    {
        if (isset($this->series)) {
            $this->series->delete();
        }
        if (isset($this->worker)) {
            $this->worker->shutdown();
        }
        if (isset($this->committedRows)) {
            $this->committedRows->end();
        }
    }

    public function testEachPartIsATransactionOfItsOwn(): void
    {
        $credited = [];
        $this->worker->beforeCommit(function () use (&$credited): void {
            $credited[] = $this->credited();
        });

        self::assertTrue($this->series->match($this->worker, SeriesOnDisk::metadata(self::EPISODES, self::CREDITS)));

        // What the others see before each commit: the match, and three times two episodes.
        self::assertSame([0, 0, 2, 4], array_slice($credited, -4));
        self::assertSame(self::EPISODES, $this->credited());
        self::assertNull($this->dueAt());
    }

    public function testTheRecoveryCompletesTheCreditsOfABrokenMatch(): void
    {
        $this->breakOffAfterTheFirstPart();
        $dueAt = $this->dueAt();
        self::assertNotNull($dueAt);

        self::assertEquals([], $this->recovered(new DateTimeImmutable('now')), 'The worker that matched the series can still be at it.');
        $messages = $this->recovered($dueAt->modify('+1 second'));
        self::assertCount(1, $messages);
        self::assertEquals([], $this->recovered($dueAt->modify('+2 seconds')), 'One refresh is enough for a while.');

        self::assertTrue($this->series->refresh($this->worker, $messages[0], SeriesOnDisk::metadata(self::EPISODES, self::CREDITS)));
        self::assertSame(self::EPISODES, $this->credited());
        self::assertNull($this->dueAt());
        self::assertSame(
            self::EPISODES * self::CREDITS,
            $this->observer->fetchOne('SELECT count(*) FROM episode_person_credits credit JOIN tv_episodes episode ON episode.id = credit.episode_id WHERE episode.series_id = ?', [$this->series->id->toString()]),
        );
    }

    /** Another match, or a refresh that the recovery asked for, has announced its own credits meanwhile. */
    public function testAnAnnouncementThatDoesNotStandAnyMoreIsNotCompleted(): void
    {
        $this->worker->afterCommit(function (): void {
            if ($this->credited() === 2) {
                $this->observer->executeStatement("UPDATE video_match_states SET credits_due_at = '2030-01-01 00:00:00+00' WHERE series_id = ?", [$this->series->id->toString()]);
            }
        });

        self::assertTrue($this->series->match($this->worker, SeriesOnDisk::metadata(self::EPISODES, self::CREDITS)));

        self::assertSame(2, $this->credited());
        self::assertSame('2030-01-01', $this->dueAt()?->format('Y-m-d'), 'The other announcement stands.');
    }

    /** Until a provider has answered, an episode has no credits instead of those of the other series. */
    public function testAMatchWithAnotherEntryTakesTheFormerCreditsAway(): void
    {
        self::assertTrue($this->series->match($this->worker, SeriesOnDisk::metadata(self::EPISODES, self::CREDITS)));
        self::assertSame(self::EPISODES, $this->credited());
        $this->worker->beforeCommit(function (): void {
            // The match has committed, and this is the first part of the new credits.
            if ($this->credited() === 0) {
                throw new RuntimeException('The worker is gone.');
            }
        });

        self::assertTrue($this->series->match($this->worker, SeriesOnDisk::metadata(self::EPISODES, self::CREDITS, entry: '4100'), 'admin'));

        self::assertSame(0, $this->credited());
        self::assertNotNull($this->dueAt());
    }

    /** The web server leaves the new credits to a worker, and the episodes have none until then. */
    public function testAnAdministratorWhoMatchesWithAnotherEntryTakesTheFormerCreditsAway(): void
    {
        self::assertTrue($this->series->match($this->worker, SeriesOnDisk::metadata(self::EPISODES, self::CREDITS)));
        self::assertSame(self::EPISODES, $this->credited());
        $another = SeriesOnDisk::metadata(self::EPISODES, self::CREDITS, entry: '4100');

        self::assertTrue($this->series->rematch($this->worker, $another));

        self::assertSame(0, $this->credited());
        $dueAt = $this->dueAt();
        self::assertNotNull($dueAt);
        $messages = $this->recovered($dueAt);
        self::assertCount(1, $messages);
        self::assertTrue($this->series->refresh($this->worker, $messages[0], $another));
        self::assertSame(self::EPISODES, $this->credited());
        self::assertNull($this->dueAt());
    }

    /** The same entry has the same people, who stay until a worker has written them anew. */
    public function testAnAdministratorWhoMatchesWithTheSameEntryKeepsTheCredits(): void
    {
        $metadata = SeriesOnDisk::metadata(self::EPISODES, self::CREDITS);
        self::assertTrue($this->series->match($this->worker, $metadata));

        self::assertTrue($this->series->rematch($this->worker, $metadata));

        self::assertSame(self::EPISODES, $this->credited());
        self::assertNotNull($this->dueAt());
    }

    /** A provider that is away for long is asked less and less often. */
    public function testTheRecoveryWaitsLongerTheOlderTheMatchIs(): void
    {
        $this->breakOffAfterTheFirstPart();
        $dueAt = $this->dueAt() ?? self::fail('The credits are awaited.');
        foreach (['2 days' => 2, '30 days' => 7] as $age => $days) {
            $this->observer->executeStatement('UPDATE video_match_states SET credits_due_at = :due, checked_at = CAST(:due AS timestamptz) - CAST(:age AS interval) WHERE series_id = :series', [
                'due' => $dueAt->format(DATE_RFC3339), 'age' => $age, 'series' => $this->series->id->toString(),
            ]);

            self::assertCount(1, $this->recovered($dueAt));

            self::assertSame($days, $dueAt->diff($this->dueAt() ?? $dueAt)->days, $age);
        }
    }

    private function breakOffAfterTheFirstPart(): void
    {
        $this->worker->beforeCommit(function (): void {
            if ($this->credited() === 2) {
                throw new RuntimeException('The worker is gone.');
            }
        });
        self::assertTrue($this->series->match($this->worker, SeriesOnDisk::metadata(self::EPISODES, self::CREDITS)), 'The match itself is done.');
        self::assertSame(2, $this->credited());
        $this->worker->beforeCommit(null);
    }

    /** @return list<RefreshVideoMatchMessage> what the recovery asks for at that time */
    private function recovered(DateTimeImmutable $now): array
    {
        $messages = [];
        $bus = $this->createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(function (object $message) use (&$messages): Envelope {
            if ($message instanceof RefreshVideoMatchMessage && $message->titleId->equals($this->series->id)) {
                $messages[] = $message;
            }

            return new Envelope($message);
        });
        new RecoverVideoMatchQueueHandler(
            $this->worker->service(VideoMatchStateRepositoryInterface::class),
            $this->worker->service(VideoMatchTargetLoaderInterface::class),
            $this->worker->service(VideoMatchRequester::class),
            $bus,
            new MockClock($now),
        )(new RecoverVideoMatchQueueCommand());

        return $messages;
    }

    /** How many episodes have their credits, as another session sees it. */
    private function credited(): int
    {
        return $this->observer->fetchOne(
            'SELECT count(DISTINCT credit.episode_id) FROM episode_person_credits credit JOIN tv_episodes episode ON episode.id = credit.episode_id WHERE episode.series_id = ?',
            [$this->series->id->toString()],
        );
    }

    private function dueAt(): ?DateTimeImmutable
    {
        $due = $this->observer->fetchOne('SELECT credits_due_at FROM video_match_states WHERE series_id = ?', [$this->series->id->toString()]);

        return is_string($due) ? new DateTimeImmutable($due) : null;
    }
}
