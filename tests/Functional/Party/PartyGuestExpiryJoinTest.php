<?php

declare(strict_types=1);

namespace App\Tests\Functional\Party;

use App\Auth\Application\Port\GuestAccountsInterface;
use App\Auth\Domain\Model\GuestAccountExpiry;
use App\Auth\Domain\Model\User;
use App\Catalog\Infrastructure\Doctrine\Entity\VideoEntity;
use App\Library\Application\Port\LibraryAccessPortInterface;
use App\Party\Application\Command\CreatePartySessionCommand;
use App\Party\Application\Command\JoinPartySessionCommand;
use App\Party\Application\DTO\PartyMediaReference;
use App\Party\Application\DTO\PartyMediaType;
use App\Party\Application\Exception\PartyRefusal;
use App\Party\Application\Exception\PartyRefusedException;
use App\Party\Application\Port\PartyUserLockPortInterface;
use App\Party\Application\Service\HostingEligibility;
use App\Party\Domain\ValueObject\PartyKind;
use App\Shared\Application\Exception\HandlerFailure;
use App\Shared\Domain\Model\Uuid;
use App\Tests\Functional\Auth\SetsUpGuests;
use App\Tests\Functional\TestCase;
use App\UserPreference\Application\Port\UserSettingsContractInterface;
use Doctrine\DBAL\Connection;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * A guest whose expiry has passed is refused a party join and a party creation as a disabled
 * account is, though the expired-guest sweep has not disabled it yet. A socket opened before the
 * expiry sends its join through the bus with no further authentication, so these joins do too. The
 * refusal is the user lock a join, a creation and a party room's opening take before the party's
 * row; a guest whose expiry is "never" stores none and passes it. A guest never hosts, so its
 * creation stops at the hosting rule before that lock; with the hosting rule replaced by one that
 * lets a guest through, the lock refuses the expired guest's creation on its own.
 *
 * Guests are created before the library, because creating one clears the entity manager and would
 * detach the library the movie is persisted into.
 */
final class PartyGuestExpiryJoinTest extends TestCase
{
    use PartyFixtures;
    use SetsUpGuests;

    private Connection $connection;

    protected function setUp(): void
    {
        parent::setUp();
        $this->connection = self::getContainer()->get(Connection::class);
    }

    public function testAnExpiredGuestsJoinIsRefusedAsADisabledAccountsJoinIs(): void
    {
        $guest = $this->createGuest(GuestAccountExpiry::Day)->user;
        $library = $this->library();
        $host = $this->viewer($library);
        $disabled = $this->createTestUser();
        $party = $this->createParty($host, $this->video($library));
        $this->invite($host, $guest, $party);
        $this->invite($host, $disabled, $party);
        $this->expire($guest);
        $this->connection->executeStatement('UPDATE users SET disabled = true WHERE id = :user', ['user' => $disabled->getId()->toString()]);

        $refusals = array_map(fn (User $user): \Throwable => $this->joinFailure($user, $party), [$guest, $disabled]);

        foreach ($refusals as $refusal) {
            self::assertInstanceOf(AccessDeniedException::class, $refusal, (string) $refusal);
            self::assertSame('This account cannot join parties.', $refusal->getMessage());
        }
        self::assertSame(0, $this->liveParticipations($guest), 'The refused join took no place in the party.');
    }

    public function testAGuestWhoseExpiryIsNeverJoins(): void
    {
        $guest = $this->createGuest(GuestAccountExpiry::Never)->user;
        $library = $this->library();
        $host = $this->viewer($library);
        $party = $this->createParty($host, $this->video($library));
        $this->invite($host, $guest, $party);

        $this->bus()->dispatch(new JoinPartySessionCommand($guest->getId(), $this->partyId($party)));

        self::assertSame(1, $this->liveParticipations($guest));
    }

    public function testTheJoinLockHoldsNoExpiredGuestAndHoldsAGuestWithoutExpiry(): void
    {
        $expired = $this->createGuest(GuestAccountExpiry::Day)->user;
        $lasting = $this->createGuest(GuestAccountExpiry::Never)->user;
        $current = $this->createGuest(GuestAccountExpiry::Day)->user;
        $this->expire($expired);
        $locks = self::getContainer()->get(PartyUserLockPortInterface::class);

        $held = $this->connection->transactional(static fn (): array => array_map(
            static fn (User $user): bool => $locks->holdForJoin($user->getId()),
            [$expired, $lasting, $current],
        ));

        self::assertSame([false, true, true], $held, 'A creation and a party room\'s opening take this lock as a join does.');
    }

    public function testAGuestsCreationStopsAtTheHostingRuleBeforeTheUserLock(): void
    {
        $guest = $this->createGuest(GuestAccountExpiry::Day)->user;
        $video = $this->video($this->library());
        $this->expire($guest);

        $failure = $this->creationFailure($guest, $video);

        self::assertInstanceOf(PartyRefusedException::class, $failure, (string) $failure);
        self::assertSame(PartyRefusal::MayNotHost, $failure->refusal, 'A guest never hosts, so the creation stops before the user lock.');
        self::assertSame(0, $this->liveParticipations($guest));
    }

    public function testAnExpiredGuestsCreationIsRefusedAtTheUserLockWhenTheHostingRuleLetsItThrough(): void
    {
        $expired = $this->createGuest(GuestAccountExpiry::Day)->user;
        $current = $this->createGuest(GuestAccountExpiry::Day)->user;
        $library = $this->library();
        $video = $this->video($library);
        foreach ([$expired, $current] as $guest) {
            self::getContainer()->get(LibraryAccessPortInterface::class)->grant($guest->getId(), $library->getId());
        }
        $this->expire($expired);
        // A hosting rule that counts nobody as a guest, so the user lock decides alone.
        self::getContainer()->set(HostingEligibility::class, new HostingEligibility(
            self::getContainer()->get(UserSettingsContractInterface::class),
            new class implements GuestAccountsInterface {
                public function isGuest(Uuid $userId): bool
                {
                    return false;
                }
            },
        ));

        $failure = $this->creationFailure($expired, $video);
        $this->bus()->dispatch($this->creation($current, $video));

        self::assertInstanceOf(AccessDeniedException::class, $failure, (string) $failure);
        self::assertSame('This account cannot start parties.', $failure->getMessage());
        self::assertSame([0, 1], [$this->liveParticipations($expired), $this->liveParticipations($current)]);
    }

    private function creation(User $host, VideoEntity $video): CreatePartySessionCommand
    {
        return new CreatePartySessionCommand(
            hostUserId: $host->getId(),
            kind: PartyKind::WatchParty,
            item: new PartyMediaReference(PartyMediaType::Video, $video->getPublicId()),
        );
    }

    private function creationFailure(User $host, VideoEntity $video): \Throwable
    {
        try {
            $this->bus()->dispatch($this->creation($host, $video));
        } catch (\Throwable $thrown) {
            return HandlerFailure::cause($thrown);
        }
        self::fail('The creation must be refused.');
    }

    private function joinFailure(User $user, string $party): \Throwable
    {
        try {
            $this->bus()->dispatch(new JoinPartySessionCommand($user->getId(), $this->partyId($party)));
        } catch (\Throwable $thrown) {
            return HandlerFailure::cause($thrown);
        }
        self::fail('The join must be refused.');
    }

    /** Moves the guest's expiry a minute into the past, as the sweep would find it. */
    private function expire(User $guest): void
    {
        $this->connection->executeStatement(
            "UPDATE users SET guest_expires_at = clock_timestamp() - interval '1 minute' WHERE id = :user",
            ['user' => $guest->getId()->toString()],
        );
    }

    private function partyId(string $party): Uuid
    {
        return Uuid::fromString((string) $this->connection->fetchOne('SELECT id FROM party_sessions WHERE public_id = :party', ['party' => $party]));
    }

    private function liveParticipations(User $user): int
    {
        return (int) $this->connection->fetchOne(
            'SELECT count(*) FROM party_participants WHERE user_id = :user AND left_at IS NULL',
            ['user' => $user->getId()->toString()],
        );
    }

    private function bus(): MessageBusInterface
    {
        $bus = self::getContainer()->get(MessageBusInterface::class);
        self::assertInstanceOf(MessageBusInterface::class, $bus);

        return $bus;
    }
}
