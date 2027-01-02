<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Shared\Application\Exception\LockWaitFault;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use App\SpokenAudio\Application\Command\EndPodcastSubscriptionCommand;
use App\SpokenAudio\Application\Command\ReadDueFeedsCommand;
use App\SpokenAudio\Application\Command\ReportEpisodePositionCommand;
use App\SpokenAudio\Application\Command\SubscribeToPodcastCommand;
use App\SpokenAudio\Application\Exception\PodcastNotFoundException;
use App\Tests\Fixtures\Podcasts\FollowedPodcast;
use App\Tests\Fixtures\Podcasts\PodcastPublisher;
use App\Tests\Fixtures\QuickPassword;
use App\Tests\Fixtures\Shared\CommittedRows;
use App\Tests\Fixtures\Shared\JobKernel;
use Baander\HttpClient\PublicDownload;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Tools\DsnParser;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;

/** The end of a subscription removes its podcast in several transactions. Members go on beside them, and one that breaks off is finished. */
final class PodcastRemovalInPartsTest extends TestCase
{
    private static string $directory;

    private JobKernel $ending;
    private JobKernel $other;
    private PodcastPublisher $publisher;
    private Connection $observer;
    private CommittedRows $committedRows;
    private FollowedPodcast $podcast;
    private string $member;

    /** @var array{id: string, public_id: string} an episode with a file */
    private array $heard;

    public static function setUpBeforeClass(): void
    {
        self::$directory = sys_get_temp_dir() . '/baander-removal-parts-' . bin2hex(random_bytes(8));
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
        $this->publisher->answers[FollowedPodcast::FEED] = PodcastPublisher::feed('Havnesnak', FollowedPodcast::episodes(300));
        $this->ending = $this->kernel();
        $this->other = $this->kernel();
        $this->podcast = FollowedPodcast::insert($this->observer);
        $this->member = Uuid::v7()->toString();
        $this->observer->executeStatement(
            "INSERT INTO users (id, public_id, name, email, password, email_verified_at, created_at, updated_at) VALUES (?, ?, 'Ghita Nørby', ?, ?, now(), now(), now())",
            [$this->member, new PublicId()->toString(), bin2hex(random_bytes(8)) . '@baander.app', QuickPassword::hash('the-password')],
        );
        $this->observer->executeStatement('INSERT INTO user_library_access (user_id, library_id) VALUES (?, ?)', [$this->member, $this->podcast->library->toString()]);
        $this->observer->executeStatement('INSERT INTO podcast_show_choices (user_id, show_id, oldest_first, notify) VALUES (?, ?, FALSE, TRUE)', [$this->member, $this->podcast->show]);
        $this->podcast->read($this->other);
        self::assertSame(300, $this->podcast->count());
        $this->heard = $this->observer->fetchAssociative('SELECT id, public_id FROM podcast_episodes WHERE show_id = ? ORDER BY published_at DESC, id DESC LIMIT 1', [$this->podcast->show]) ?: self::fail('There are episodes.');
        $this->observer->executeStatement("UPDATE podcast_episodes SET path = '/storage/heard.mp3', hash = 'heard', condition = 'readable', size = 1, length_ms = 600000 WHERE id = ?", [$this->heard['id']]);
        $this->observer->executeStatement(
            "INSERT INTO library_file_index (id, library_id, path, hash, size, extension, modified_at, discovered_at, available) VALUES (gen_random_uuid(), ?, '/storage/heard.mp3', 'heard', 1, 'mp3', 0, now(), TRUE)",
            [$this->podcast->library->toString()],
        );
        foreach ([$this->other->connection(), $this->observer] as $session) {
            $session->executeStatement("SET lock_timeout = '100ms'");
        }
    }

    protected function tearDown(): void
    {
        if (isset($this->podcast)) {
            $this->podcast->delete();
        }
        if (isset($this->member)) {
            $this->observer->executeStatement('DELETE FROM users WHERE id = ?', [$this->member]);
        }
        foreach ([$this->ending ?? null, $this->other ?? null] as $kernel) {
            $kernel?->shutdown();
        }
        if (isset($this->committedRows)) {
            $this->committedRows->end();
        }
    }

    public function testAMemberListensUntilTheEpisodeGoes(): void
    {
        $reported = 0;
        $waited = 0;
        $this->ending->beforeCommit(function () use (&$reported, &$waited): void {
            self::assertSame(1, $this->observer->fetchOne('SELECT 1 FROM users WHERE id = ? FOR NO KEY UPDATE', [$this->member]), 'The member can sign in.');
            if ($this->observer->fetchOne('SELECT 1 FROM podcast_episodes WHERE id = ? FOR KEY SHARE SKIP LOCKED', [$this->heard['id']]) === 1) {
                $this->report(60_000 + ++$reported);

                return;
            }
            try {
                $this->report(1);
            } catch (HandlerFailedException $failure) {
                $waited += $failure->getWrappedExceptions(LockWaitFault::class) === [] ? 0 : 1;
            }
        });

        $this->end();

        self::assertGreaterThan(2, $reported, 'Only the part with the episode holds it.');
        self::assertSame(1, $waited);
        $this->assertNothingLeft();
        try {
            $this->report(2);
            self::fail('The episode is gone.');
        } catch (HandlerFailedException $failure) {
            self::assertCount(1, $failure->getWrappedExceptions(PodcastNotFoundException::class));
        }
    }

    /** Without the feed the podcast is a new one for somebody who adds it, and no reading files the removed episodes again. */
    public function testThePodcastCanBeAddedAnewBetweenTheParts(): void
    {
        $parts = 0;
        $this->ending->afterCommit(function () use (&$parts): void {
            if (++$parts === 2) {
                $this->podcast->read($this->other);
                self::assertSame(290, $this->podcast->count());
                $this->other->service(MessageBusInterface::class)->dispatch(new SubscribeToPodcastCommand(
                    Uuid::fromString($this->member),
                    LibraryReadScope::restricted([$this->podcast->library]),
                    $this->podcast->libraryId,
                    FollowedPodcast::FEED,
                ));
            }
        });

        $this->end();

        $shows = $this->observer->fetchFirstColumn('SELECT show_id FROM podcast_feeds WHERE library_id = ?', [$this->podcast->library->toString()]);
        self::assertCount(1, $shows);
        self::assertNotSame($this->podcast->show, $shows[0]);
        self::assertSame(0, $this->observer->fetchOne('SELECT count(*) FROM podcast_shows WHERE id = ?', [$this->podcast->show]));
        self::assertGreaterThan(0, $this->observer->fetchOne('SELECT count(*) FROM podcast_episodes WHERE show_id = ?', [$shows[0]]));
    }

    /** @param 'feed'|'episodes'|'show' $breaksAt the transaction in which the process ends; of the episodes, the second one */
    #[TestWith(['feed', 300, 300])]
    #[TestWith(['episodes', 1, 290])]
    #[TestWith(['show', 0, 0])]
    public function testAnEndThatBreaksOffIsFinished(string $breaksAt, int $atLeast, int $atMost): void
    {
        $transactions = 0;
        $this->ending->beforeCommit(function () use (&$transactions, $breaksAt): void {
            ++$transactions;
            $isHere = match ($breaksAt) {
                'feed' => $transactions === 1,
                'episodes' => $transactions === 3,
                'show' => $this->ending->connection()->fetchOne('SELECT 1 FROM podcast_shows WHERE id = ?', [$this->podcast->show]) === false,
            };
            if ($isHere) {
                throw new RuntimeException('The worker is gone.');
            }
        });
        try {
            $this->end();
            self::fail('The end breaks off.');
        } catch (HandlerFailedException $failure) {
            self::assertStringContainsString('The worker is gone.', $failure->getMessage());
        }
        self::assertSame(1, $this->observer->fetchOne('SELECT count(*) FROM podcast_shows WHERE id = ?', [$this->podcast->show]));
        $left = $this->podcast->count();
        self::assertTrue($left >= $atLeast && $left <= $atMost, "{$left} episodes are left.");
        $this->ending->beforeCommit(null);

        if ($breaksAt === 'feed') {
            self::assertSame(1, $this->observer->fetchOne('SELECT count(*) FROM podcast_feeds WHERE show_id = ?', [$this->podcast->show]));
            $this->end();
        } else {
            $this->other->service(MessageBusInterface::class)->dispatch(new ReadDueFeedsCommand());
        }

        $this->assertNothingLeft();
    }

    /** Podcasts from a folder of the administrator have no feed either. */
    public function testAShowOfAFolderLibraryIsNotTakenForOneThatIsEnding(): void
    {
        $library = Uuid::v7()->toString();
        $this->observer->executeStatement(
            "INSERT INTO libraries (id, public_id, name, slug, path, type, sort_order, kept, created_at, updated_at) VALUES (?, ?, 'Own podcasts', ?, ?, 'podcast', 0, FALSE, now(), now())",
            [$library, new PublicId()->toString(), 'own-' . $library, '/media/own-' . $library],
        );
        try {
            $this->observer->executeStatement(
                "INSERT INTO podcast_shows (id, public_id, library_id, folder, title, described, locked_fields, search_key, created_at, updated_at) VALUES (?, ?, ?, 'Havnesnak', 'Havnesnak', '[]', '[]', 'havnesnak', now(), now())",
                [Uuid::v7()->toString(), new PublicId()->toString(), $library],
            );

            $this->other->service(MessageBusInterface::class)->dispatch(new ReadDueFeedsCommand());

            self::assertSame(1, $this->observer->fetchOne('SELECT count(*) FROM podcast_shows WHERE library_id = ?', [$library]));
        } finally {
            $this->observer->executeStatement('DELETE FROM podcast_shows WHERE library_id = ?', [$library]);
            $this->observer->executeStatement('DELETE FROM libraries WHERE id = ?', [$library]);
        }
    }

    /** It goes before the first clean-up of files, because the removal still knows the library after that. */
    public function testALibraryThatGoesMeanwhileTakesTheRestWithIt(): void
    {
        $parts = 0;
        $this->ending->afterCommit(function () use (&$parts): void {
            if (++$parts === 2) {
                $this->podcast->delete();
            }
        });

        $this->end();

        $this->assertNothingLeft();
    }

    /** The deletion of a library takes the feeds first and the shows later. Once its claim has lapsed, nobody works on it any more. */
    public function testADeletionOfTheLibraryIsLeftAloneWhileItsClaimLasts(): void
    {
        $this->observer->executeStatement('DELETE FROM podcast_feeds WHERE show_id = ?', [$this->podcast->show]);
        $claim = fn (string $expires): int|string => $this->observer->executeStatement(
            "UPDATE libraries SET claim_id = gen_random_uuid(), claim_kind = 'delete', claim_expires_at = now() + CAST(? AS interval) WHERE id = ?",
            [$expires, $this->podcast->library->toString()],
        );
        $claim('1 minute');

        $this->other->service(MessageBusInterface::class)->dispatch(new ReadDueFeedsCommand());
        self::assertSame(300, $this->podcast->count());

        $claim('-1 second');
        $this->other->service(MessageBusInterface::class)->dispatch(new ReadDueFeedsCommand());
        $this->assertNothingLeft();
    }

    private function end(): void
    {
        $this->ending->service(MessageBusInterface::class)->dispatch(
            new EndPodcastSubscriptionCommand(Uuid::fromString($this->member), LibraryReadScope::restricted([$this->podcast->library]), $this->podcast->showId, isAdministrator: true),
        );
    }

    private function report(int $offset): void
    {
        $episode = PublicId::fromString($this->heard['public_id']);
        $this->other->service(MessageBusInterface::class)->dispatch(
            new ReportEpisodePositionCommand(Uuid::fromString($this->member), $episode, LibraryReadScope::restricted([$this->podcast->library]), $episode, $offset, new DateTimeImmutable()),
        );
    }

    private function assertNothingLeft(): void
    {
        foreach (['podcast_shows', 'podcast_episodes', 'podcast_feeds', 'library_file_index'] as $table) {
            self::assertSame(0, $this->observer->fetchOne("SELECT count(*) FROM {$table} WHERE library_id = ?", [$this->podcast->library->toString()]), $table);
        }
        self::assertSame(0, $this->observer->fetchOne('SELECT count(*) FROM listening_positions WHERE user_id = ?', [$this->member]));
        self::assertSame(0, $this->observer->fetchOne('SELECT count(*) FROM podcast_show_choices WHERE user_id = ?', [$this->member]));
    }

    private function kernel(): JobKernel
    {
        $kernel = JobKernel::start(self::$directory, [MessageBusInterface::class]);
        $kernel->getContainer()->set(PublicDownload::class, $this->publisher->download());

        return $kernel;
    }
}
