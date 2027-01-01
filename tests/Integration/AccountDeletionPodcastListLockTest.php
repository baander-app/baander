<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Auth\Application\Port\GuestAccountsInterface;
use App\Library\Application\Port\LibraryReadScopeProviderInterface;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use App\SpokenAudio\Application\Command\BringPodcastListCommand;
use App\SpokenAudio\Application\Command\EndPodcastListCommand;
use App\SpokenAudio\Application\CommandHandler\BringPodcastListHandler;
use App\SpokenAudio\Application\CommandHandler\EndPodcastListHandler;
use App\SpokenAudio\Application\DTO\BroughtPodcast;
use App\SpokenAudio\Application\DTO\ListedPodcast;
use App\SpokenAudio\Application\DTO\PodcastLibrary;
use App\SpokenAudio\Application\Port\SubscriptionsInterface;
use App\SpokenAudio\Application\Service\ListSubscribing;
use App\SpokenAudio\Application\Service\SubscriptionPermission;
use App\SpokenAudio\Application\Settings\SpokenAudioSettingDefinitions;
use App\SpokenAudio\Domain\ValueObject\AwaitedState;
use App\SpokenAudio\Infrastructure\Doctrine\AwaitedSubscriptionStore;
use App\SpokenAudio\Infrastructure\Doctrine\ListeningPositionStore;
use App\SpokenAudio\Infrastructure\Doctrine\PodcastFeedStore;
use App\SpokenAudio\Infrastructure\Doctrine\Repository\PodcastRepository;
use App\SpokenAudio\Infrastructure\Feed\OpmlFile;
use App\Tests\Fixtures\Catalog\ArtistImportIdentityRace;
use App\Tests\Fixtures\Party\PartyCreationRace;
use App\Tests\Fixtures\Party\RacesAccountDeletion;
use App\Tests\Support\FixtureTables;
use App\UserPreference\Application\Port\UserSettingsContractInterface;
use App\UserPreference\Application\Port\UserSettingView;
use DateTimeImmutable;
use Doctrine\ORM\EntityManager;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;

/** Whatever writes the podcasts of a member's lists holds the account first, so that its deletion waits before it holds anything. */
final class AccountDeletionPodcastListLockTest extends TestCase
{
    use RacesAccountDeletion {
        setUp as private setUpRace;
    }

    private Uuid $library;

    /** @var array{id: Uuid, publicId: string, email: string} */
    private array $member;

    /** What began to wait while the writer held its locks. */
    private ?string $awaited = null;

    protected function setUp(): void
    {
        $this->setUpRace();
        FixtureTables::copy($this->observer, ['libraries', 'podcast_feeds', 'podcast_awaited_subscriptions', 'podcast_show_choices', 'listening_positions']);
        $this->observer->executeStatement('ALTER TABLE podcast_awaited_subscriptions ADD CONSTRAINT fk_podcast_awaited_subscriptions_user_id FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE');
        $this->library = Uuid::v7();
        $this->observer->executeStatement(
            "INSERT INTO libraries (id, public_id, name, slug, path, type, filesystem_type, sort_order, kept, created_at, updated_at)
             VALUES (?, 'podcastLibrary0000001', 'Podcasts', 'podcasts', '/storage/podcasts', 'podcast', 'local', 0, TRUE, now(), now())",
            [$this->library->toString()],
        );
        $this->member = $this->user('Member');
        new AwaitedSubscriptionStore($this->observer)->add($this->member['id'], $this->library, [BroughtPodcast::of(new ListedPodcast('Molen', 'https://media.baander.app/molen.xml'))], new DateTimeImmutable('-1 minute'));
    }

    public function testADeletionThatMeetsATurn(): void
    {
        $this->meet(fn (callable $meanwhile): bool => $this->subscribing($meanwhile)->turn($this->member['id']));
    }

    public function testADeletionThatMeetsTheOutcomeOfATurn(): void
    {
        $transactions = 0;
        $this->meet(fn (callable $meanwhile): bool => $this->subscribing(static function () use (&$transactions, $meanwhile): void {
            if (++$transactions === 2) {
                $meanwhile();
            }
        })->turn($this->member['id']));
    }

    public function testADeletionThatMeetsTheEndOfAList(): void
    {
        $this->meet(function (callable $meanwhile): void {
            $manager = $this->entityManager();
            new EndPodcastListHandler(new AwaitedSubscriptionStore($this->writer), new ListeningPositionStore($this->writer), new PodcastFeedStore($this->writer), PartyCreationRace::transaction($manager, $meanwhile))(
                new EndPodcastListCommand($this->member['id'], AwaitedState::Waiting),
            );
        });
    }

    /** A new podcast would lock the account by its foreign key. One that was refused before does not. */
    public function testADeletionThatMeetsAListThatIsBroughtAgain(): void
    {
        $this->observer->executeStatement("UPDATE podcast_awaited_subscriptions SET state = 'refused', reason = 'not_found', next_try_at = NULL");

        $this->meet(function (callable $meanwhile): void {
            $manager = $this->entityManager();
            $subscriptions = $this->createStub(SubscriptionsInterface::class);
            $subscriptions->method('findLibrary')->willReturn(new PodcastLibrary($this->library, true));
            $allowed = $this->createStub(UserSettingsContractInterface::class);
            $allowed->method('setting')->willReturn(new UserSettingView(SpokenAudioSettingDefinitions::SUBSCRIBE, 'May subscribe', 'boolean', [], false, null, true, true, true, 'default'));
            new BringPodcastListHandler(
                new SubscriptionPermission($this->createStub(GuestAccountsInterface::class), $allowed),
                $subscriptions,
                new OpmlFile(),
                new PodcastRepository($manager),
                new PodcastFeedStore($this->writer),
                new AwaitedSubscriptionStore($this->writer),
                new ListeningPositionStore($this->writer),
                PartyCreationRace::transaction($manager, $meanwhile),
                $this->bus(),
                new NativeClock(),
            )(new BringPodcastListCommand($this->member['id'], LibraryReadScope::unrestricted(), new PublicId(), new OpmlFile()->write([new ListedPodcast('Molen', 'https://media.baander.app/molen.xml')])));
        });
    }

    /** @param callable(callable(): void): mixed $write gets what has to run before its transaction commits */
    private function meet(callable $write): void
    {
        $deletion = null;
        $write(function () use (&$deletion): void {
            if ($deletion !== null) {
                return;
            }
            $deletion = $this->start('delete', $this->member['email']);
            $this->awaited = $this->awaitWait($deletion);
        });

        self::assertSame('users ' . $this->member['id']->toString(), $this->awaited, 'The deletion waits before it holds anything else.');
        self::assertNotNull($deletion);
        self::assertSame(['done' => true], $this->finish($deletion));
        self::assertSame(0, $this->observer->fetchOne('SELECT count(*) FROM podcast_awaited_subscriptions'));
    }

    private function subscribing(callable $meanwhile): ListSubscribing
    {
        $scopes = $this->createStub(LibraryReadScopeProviderInterface::class);
        $scopes->method('forUser')->willReturn(LibraryReadScope::unrestricted());

        return new ListSubscribing(
            new AwaitedSubscriptionStore($this->writer),
            new ListeningPositionStore($this->writer),
            new PodcastFeedStore($this->writer),
            $scopes,
            PartyCreationRace::transaction($this->entityManager(), $meanwhile),
            $this->bus(),
            new NativeClock(),
        );
    }

    private function bus(): MessageBusInterface
    {
        $bus = $this->createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(static fn (object $message): Envelope => new Envelope($message));

        return $bus;
    }

    private function entityManager(): EntityManager
    {
        return ArtistImportIdentityRace::entityManager($this->writer);
    }
}
