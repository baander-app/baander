<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Auth\Application\Port\GuestAccountsInterface;
use App\Shared\Application\Port\SleeperInterface;
use App\Shared\Application\Port\SystemSettingsPortInterface;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use App\SpokenAudio\Application\Command\SubscribeToPodcastCommand;
use App\SpokenAudio\Application\CommandHandler\SubscribeToPodcastHandler;
use App\SpokenAudio\Application\DTO\FetchedFeed;
use App\SpokenAudio\Application\DTO\PodcastLibrary;
use App\SpokenAudio\Application\DTO\Subscribed;
use App\SpokenAudio\Application\Port\FeedSourceInterface;
use App\SpokenAudio\Application\Port\SubscriptionsInterface;
use App\SpokenAudio\Application\Service\FeedFiling;
use App\SpokenAudio\Application\Service\FeedPictures;
use App\SpokenAudio\Application\Service\SubscriptionPermission;
use App\SpokenAudio\Application\Settings\SpokenAudioSettingDefinitions;
use App\SpokenAudio\Domain\ValueObject\FeedAddress;
use App\SpokenAudio\Infrastructure\Doctrine\EpisodeQueue;
use App\SpokenAudio\Infrastructure\Doctrine\ListeningPositionStore;
use App\SpokenAudio\Infrastructure\Doctrine\PodcastFeedStore;
use App\SpokenAudio\Infrastructure\Doctrine\Repository\PodcastRepository;
use App\SpokenAudio\Infrastructure\Feed\FeedReader;
use App\Tests\Fixtures\Catalog\ArtistImportIdentityRace;
use App\Tests\Fixtures\Party\PartyCreationRace;
use App\Tests\Fixtures\Party\PartyRaceChild;
use App\Tests\Fixtures\Party\RacesAccountDeletion;
use App\Tests\Fixtures\Podcasts\PodcastPublisher;
use App\Tests\Support\FixtureTables;
use App\UserPreference\Application\Port\UserSettingsContractInterface;
use App\UserPreference\Application\Port\UserSettingView;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;

/** A subscription begins with the account of its member, and its end locks the places of all listeners in the order of an account deletion. */
final class AccountDeletionSubscriptionLockTest extends TestCase
{
    use RacesAccountDeletion {
        setUp as private setUpRace;
    }

    private Uuid $library;

    /** @var array{id: Uuid, publicId: string, email: string} */
    private array $member;

    protected function setUp(): void
    {
        $this->setUpRace();
        FixtureTables::copy($this->observer, [
            'libraries', 'library_file_index', 'podcast_shows', 'podcast_episodes', 'podcast_chapters', 'podcast_feeds', 'podcast_enclosures', 'podcast_show_choices', 'listening_positions',
        ]);
        foreach (['podcast_show_choices', 'listening_positions'] as $table) {
            $this->observer->executeStatement("ALTER TABLE {$table} ADD CONSTRAINT fk_{$table}_user_id FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE");
        }
        $this->observer->executeStatement('ALTER TABLE podcast_feeds ADD CONSTRAINT fk_podcast_feeds_added_by FOREIGN KEY (added_by) REFERENCES users (id) ON DELETE SET NULL');
        $this->library = Uuid::v7();
        $this->observer->executeStatement(
            "INSERT INTO libraries (id, public_id, name, slug, path, type, filesystem_type, sort_order, kept, created_at, updated_at)
             VALUES (?, 'podcastLibrary0000001', 'Podcasts', 'podcasts', '/storage/podcasts', 'podcast', 'local', 0, TRUE, now(), now())",
            [$this->library->toString()],
        );
        $this->member = $this->user('Member');
    }

    public function testADeletionThatMeetsANewSubscription(): void
    {
        $deletion = null;

        $subscribed = $this->subscribe(function () use (&$deletion): void {
            $deletion = $this->start('delete', $this->member['email']);
            self::assertSame('users ' . $this->member['id']->toString(), $this->awaitWait($deletion), 'It waits before it holds anything else.');
        });

        self::assertTrue($subscribed->isNew);
        self::assertNotNull($deletion);
        self::assertSame(['done' => true], $this->finish($deletion));
        // The podcast stays for the others, and forgets who added it.
        self::assertSame([['Havnesnak', null]], $this->observer->fetchAllNumeric('SELECT title, added_by FROM podcast_shows JOIN podcast_feeds ON show_id = id'));
    }

    public function testADeletionThatMeetsTheEndOfASubscription(): void
    {
        $this->subscribe();
        [$first, $second] = $this->observer->fetchFirstColumn('SELECT id FROM podcast_episodes ORDER BY id');
        // A cascade reaches the episodes by their day or as they lie in the table. In both, the one with the later ID is first here.
        $this->observer->executeStatement('UPDATE podcast_episodes SET updated_at = now() WHERE id = ?', [$first]);
        $listener = $this->user('Listener');
        foreach ([$second, $first] as $episode) {
            $this->observer->executeStatement(
                'INSERT INTO listening_positions (id, user_id, podcast_episode_id, offset_ms, time_ms, observed_at) VALUES (gen_random_uuid(), ?, ?, 1000, 1000, now())',
                [$listener['id']->toString(), $episode],
            );
        }
        $this->gate->beginTransaction();
        $this->gate->executeQuery('SELECT 1 FROM listening_positions WHERE podcast_episode_id = ? FOR UPDATE', [$first])->free();
        $deletion = $this->start('delete', $listener['email']);
        self::assertStringStartsWith('listening_positions', $this->awaitWait($deletion));
        $end = PartyRaceChild::start('../SpokenAudio/podcast-filing.php', 'podcast_filing_', $this->schema, 'end', $this->library->toString(), $this->observer->fetchOne('SELECT id FROM podcast_shows'));
        $this->children[] = $end;
        self::assertStringStartsWith('listening_positions', $this->awaitWait($end));
        // A deletion that deadlocks runs again, so its success would not show that the two met in one order.
        self::assertSame(
            [$second],
            $this->observer->fetchFirstColumn('SELECT podcast_episode_id FROM listening_positions WHERE podcast_episode_id = ? FOR UPDATE SKIP LOCKED', [$second]),
            'Neither holds the place in the later episode while it waits for that in the earlier one.',
        );

        $this->gate->rollBack();

        self::assertSame(['done' => true], $this->finish($deletion));
        self::assertSame(['done' => true], $this->finish($end));
        self::assertSame(0, $this->observer->fetchOne('SELECT count(*) FROM podcast_shows'));
    }

    /** A reading locks the rows of its show in the order of the feed, and asking again those of all shows in another one. */
    public function testAskingAgainPassesTheRowsThatAReadingHolds(): void
    {
        $this->subscribe();
        $this->observer->executeStatement("UPDATE podcast_enclosures SET state = 'failed', failure = 'storage_full'");
        $held = $this->observer->fetchOne('SELECT episode_id FROM podcast_enclosures ORDER BY episode_id LIMIT 1');
        $this->gate->beginTransaction();
        $this->gate->executeQuery('SELECT 1 FROM podcast_enclosures WHERE episode_id = ? FOR UPDATE', [$held])->free();
        $this->writer->executeStatement("SET lock_timeout = '2s'");

        new EpisodeQueue($this->writer)->askAgain(new DateTimeImmutable());

        self::assertSame(['failed', 'asked'], $this->observer->fetchFirstColumn('SELECT state FROM podcast_enclosures ORDER BY episode_id'));
    }

    /** @param (callable(): void)|null $beforeCommit */
    private function subscribe(?callable $beforeCommit = null): Subscribed
    {
        $address = FeedAddress::fromText('https://media.baander.app/havnesnak.xml');
        self::assertInstanceOf(FeedAddress::class, $address);
        $path = (string) tempnam(sys_get_temp_dir(), 'feed-');
        file_put_contents($path, PodcastPublisher::feed('Havnesnak', ['a' => ['Molen', 2], 'b' => ['Kajen', 1]]));
        $source = $this->createStub(FeedSourceInterface::class);
        $source->method('find')->willReturn(new FetchedFeed(new FeedReader(new NativeClock(), $this->createStub(SleeperInterface::class))->read($path), $address, [], null, null, static function () use ($path): void {
            unlink($path);
        }));
        $subscriptions = $this->createStub(SubscriptionsInterface::class);
        $subscriptions->method('findLibrary')->willReturn(new PodcastLibrary($this->library, true));
        $settings = $this->createStub(SystemSettingsPortInterface::class);
        $settings->method('get')->willReturnMap([[SpokenAudioSettingDefinitions::MAX_SUBSCRIPTIONS, 100], [SpokenAudioSettingDefinitions::AHEAD, 3]]);
        $allowed = $this->createStub(UserSettingsContractInterface::class);
        $allowed->method('setting')->willReturn(new UserSettingView(SpokenAudioSettingDefinitions::SUBSCRIBE, 'May subscribe', 'boolean', [], false, null, true, true, true, 'default'));
        $bus = $this->createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(static fn (object $message): Envelope => new Envelope($message));
        $manager = ArtistImportIdentityRace::entityManager($this->writer);
        $podcasts = new PodcastRepository($manager);
        $feeds = new PodcastFeedStore($this->writer);
        $pictures = new ReflectionClass(FeedPictures::class)->newInstanceWithoutConstructor();
        new ReflectionClass(FeedPictures::class)->getProperty('podcasts')->setValue($pictures, $podcasts);

        return new SubscribeToPodcastHandler(
            new SubscriptionPermission($this->createStub(GuestAccountsInterface::class), $allowed),
            $subscriptions,
            $source,
            $podcasts,
            $feeds,
            new FeedFiling($podcasts, $feeds, new NativeClock()),
            $pictures,
            new ListeningPositionStore($this->writer),
            $settings,
            PartyCreationRace::transaction($manager, $beforeCommit),
            $bus,
            new NativeClock(),
        )(new SubscribeToPodcastCommand($this->member['id'], LibraryReadScope::unrestricted(), new PublicId(), $address->url));
    }
}
