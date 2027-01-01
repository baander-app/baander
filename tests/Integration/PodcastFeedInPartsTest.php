<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Shared\Application\Exception\TransactionDeadlockException;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Tests\Fixtures\Podcasts\FollowedPodcast;
use App\Tests\Fixtures\Podcasts\PodcastPublisher;
use App\Tests\Fixtures\QuickPassword;
use App\Tests\Fixtures\Shared\CommittedRows;
use App\Tests\Fixtures\Shared\JobKernel;
use Baander\HttpClient\PublicDownload;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Tools\DsnParser;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;

/** A worker files a feed in several transactions, and what happens between two of them leaves nothing half done for good. */
final class PodcastFeedInPartsTest extends TestCase
{
    private static string $directory;

    private JobKernel $worker;
    private PodcastPublisher $publisher;
    private Connection $observer;
    private CommittedRows $committedRows;
    private FollowedPodcast $podcast;
    private string $member;

    public static function setUpBeforeClass(): void
    {
        self::$directory = sys_get_temp_dir() . '/baander-feed-parts-' . bin2hex(random_bytes(8));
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
        $this->publisher = new PodcastPublisher();
        $this->worker = $this->worker();
        $this->podcast = FollowedPodcast::insert($this->observer);
        $this->member = Uuid::v7()->toString();
        $this->observer->executeStatement(
            "INSERT INTO users (id, public_id, name, email, password, email_verified_at, created_at, updated_at) VALUES (?, ?, 'Ghita Nørby', ?, ?, now(), now(), now())",
            [$this->member, new PublicId()->toString(), bin2hex(random_bytes(8)) . '@baander.app', QuickPassword::hash('the-password')],
        );
        $this->observer->executeStatement('INSERT INTO user_library_access (user_id, library_id) VALUES (?, ?)', [$this->member, $this->podcast->library->toString()]);
        $this->observer->executeStatement('INSERT INTO podcast_show_choices (user_id, show_id, oldest_first, notify) VALUES (?, ?, FALSE, TRUE)', [$this->member, $this->podcast->show]);
    }

    protected function tearDown(): void
    {
        if (isset($this->podcast)) {
            $this->podcast->delete();
        }
        if (isset($this->member)) {
            $this->observer->executeStatement('DELETE FROM users WHERE id = ?', [$this->member]);
        }
        if (isset($this->worker)) {
            $this->worker->shutdown();
        }
        if (isset($this->committedRows)) {
            $this->committedRows->end();
        }
    }

    /** The reading breaks off in its third transaction, in the middle of the older episodes, or in the last one. */
    #[TestWith([3])]
    #[TestWith([5])]
    public function testTheNewsOfABrokenReadingComesOnceWithTheNextOne(int $breaksIn): void
    {
        $this->publishes(['a' => ['Molen', 21]]);
        $this->podcast->read($this->worker);
        $this->publishes(['new' => ['Broen', 30], ...FollowedPodcast::episodes(400), 'a' => ['Molen', 21]]);
        $transactions = 0;
        $this->worker->beforeCommit(static function () use (&$transactions, $breaksIn): void {
            if (++$transactions === $breaksIn) {
                throw new RuntimeException('The worker is gone.');
            }
        });
        try {
            $this->podcast->read($this->worker);
            self::fail('The reading breaks off.');
        } catch (HandlerFailedException $failure) {
            self::assertStringContainsString('The worker is gone.', $failure->getMessage());
        }
        self::assertSame([], $this->news());
        self::assertGreaterThan(1, $this->podcast->count(), 'The parts before it stay.');

        $this->worker->beforeCommit(null);
        $this->podcast->becomesDue();
        $this->podcast->read($this->worker);
        $this->podcast->becomesDue();
        $this->podcast->read($this->worker);

        self::assertSame(402, $this->podcast->count());
        self::assertSame([['Broen', 1]], $this->news());
    }

    /** The queue delivers the message again after moments. */
    public function testAReadingThatADeadlockEndsGoesOnWithTheNextDelivery(): void
    {
        $this->publishes(FollowedPodcast::episodes(400));
        $transactions = 0;
        $this->worker->beforeCommit(static function () use (&$transactions): void {
            // The third transaction, as often as it is tried.
            if (in_array(++$transactions, [3, 4, 5], true)) {
                throw new TransactionDeadlockException(new RuntimeException('deadlock detected'));
            }
        });
        try {
            $this->podcast->read($this->worker);
            self::fail('The reading breaks off.');
        } catch (HandlerFailedException $failure) {
            self::assertStringContainsString('deadlocked', $failure->getMessage());
        }

        $this->worker->beforeCommit(null);
        $this->podcast->read($this->worker);

        self::assertSame(400, $this->podcast->count());
    }

    public function testASecondWorkerLeavesAFeedAloneThatIsBeingFiled(): void
    {
        $this->publishes(FollowedPodcast::episodes(200));
        $second = $this->worker();
        $parts = 0;
        $this->worker->beforeCommit(function () use ($second, &$parts): void {
            // Before the first commit it would wait for the show.
            if (++$parts === 2) {
                $second->connection()->executeStatement("SET lock_timeout = '100ms'");
                $this->podcast->read($second);
            }
        });

        try {
            $this->podcast->read($this->worker);
        } finally {
            $second->shutdown();
        }

        self::assertGreaterThan(2, $parts);
        self::assertSame([FollowedPodcast::FEED], $this->publisher->asked, 'Only one of them asked for the feed.');
        self::assertSame(200, $this->podcast->count());
    }

    public function testAReadingStopsWhenThePodcastIsGone(): void
    {
        $this->publishes(FollowedPodcast::episodes(400));
        $parts = 0;
        $this->worker->beforeCommit(function () use (&$parts): void {
            ++$parts;
        });
        $this->worker->afterCommit(function () use (&$parts): void {
            if ($parts === 2) {
                $this->observer->executeStatement('DELETE FROM podcast_shows WHERE id = ?', [$this->podcast->show]);
            }
        });

        $this->podcast->read($this->worker);

        self::assertSame(0, $this->podcast->count());
        self::assertSame(3, $parts, 'The third part finds no podcast.');
    }

    /** @param array<string, array{string, int}> $episodes */
    private function publishes(array $episodes): void
    {
        $this->publisher->answers[FollowedPodcast::FEED] = PodcastPublisher::feed('Havnesnak', $episodes);
        $this->podcast->becomesDue();
    }

    /** @return list<array{string, int}> the title and the number of episodes in each news */
    private function news(): array
    {
        return array_map(
            static fn (string $payload): array => (static fn (array $news): array => [$news['episode_title'], $news['count']])(json_decode($payload, true, flags: JSON_THROW_ON_ERROR)),
            $this->observer->fetchFirstColumn("SELECT payload FROM domain_event_outbox WHERE event_name = 'podcast.new_episodes' AND payload::text LIKE ?", ["%{$this->member}%"]),
        );
    }

    private function worker(): JobKernel
    {
        $kernel = JobKernel::start(self::$directory, [MessageBusInterface::class]);
        $kernel->getContainer()->set(PublicDownload::class, $this->publisher->download());

        return $kernel;
    }
}
