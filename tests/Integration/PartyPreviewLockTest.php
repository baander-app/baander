<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Auth\Application\Port\AuthenticatedUserIdentityInterface;
use App\Party\Application\Command\SettlePartyCommand;
use App\Party\Application\CommandHandler\SettlePartyHandler;
use App\Party\Application\Service\PartyLinkPreviews;
use App\Party\Application\Service\PartyRoomAccess;
use App\Party\Application\Service\PartyRoomViews;
use App\Party\Application\Service\PartyTimelines;
use App\Party\Domain\Model\PartyParticipant;
use App\Party\Domain\Model\PartyRoom;
use App\Party\Domain\Model\SyncedPartySession;
use App\Party\Domain\ValueObject\PartyKind;
use App\Party\Infrastructure\Doctrine\DatabasePartyClock;
use App\Party\Infrastructure\Doctrine\PartyMembershipReads;
use App\Party\Infrastructure\Doctrine\PartyRoomReads;
use App\Party\Infrastructure\Doctrine\Repository\PartyBarRepository;
use App\Party\Infrastructure\Doctrine\Repository\PartyJoinRequestRepository;
use App\Party\Infrastructure\Doctrine\Repository\PartyParticipantRepository;
use App\Party\Infrastructure\Doctrine\Repository\PartyRoomRepository;
use App\Party\Infrastructure\Doctrine\Repository\SyncedPartySessionRepository;
use App\Party\Infrastructure\PartyMemberService;
use App\Party\Infrastructure\PartyPublicIdentity;
use App\Party\Infrastructure\PartySessionService;
use App\Party\Interface\Controller\PartySessionController;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Tests\Fixtures\Party\PartyCreationRace;
use App\Tests\Fixtures\Party\PartyDeletionRace;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\ORM\EntityManager;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Messenger\Handler\HandlersLocator;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\Middleware\HandleMessageMiddleware;

/**
 * A party's link preview and its room's link preview answer while another transaction holds the
 * party's row, as a turn on the party does: they read what is committed and settle it in memory.
 * The production controller and services run over a disposable schema, on a connection whose
 * lock_timeout fails a statement that waits for a row lock longer than half a second.
 */
final class PartyPreviewLockTest extends TestCase
{
    private Connection $observer;
    private Connection $app;
    private Connection $holder;
    private EntityManager $manager;
    private string $schema;
    /** A signed-in user who neither takes part in the party nor holds an invitation to it. */
    private Uuid $visitor;

    protected function setUp(): void
    {
        if (!getenv('OUTBOX_TEST_DATABASE_URL')) {
            self::markTestSkipped('Set OUTBOX_TEST_DATABASE_URL to a disposable PostgreSQL database.');
        }

        $this->schema = 'party_preview_' . (random_bytes(8) |> bin2hex(...));
        $this->observer = PartyCreationRace::connect('public');
        PartyDeletionRace::createSchema($this->observer, $this->schema);
        $this->app = PartyCreationRace::connect($this->schema);
        $this->app->executeStatement("SET lock_timeout = '500ms'");
        $this->manager = PartyDeletionRace::entityManager($this->app);
        $this->holder = PartyCreationRace::connect($this->schema);
    }

    protected function tearDown(): void
    {
        foreach ([$this->holder ?? null, $this->app ?? null] as $connection) {
            while ($connection?->isTransactionActive() === true) {
                $connection->rollBack();
            }
            $connection?->close();
        }
        if (isset($this->observer)) {
            $this->observer->executeStatement('DROP SCHEMA IF EXISTS ' . $this->schema . ' CASCADE');
            $this->observer->close();
        }
    }

    public function testThePartysLinkPreviewAnswersWhileATurnHoldsThePartysRow(): void
    {
        [$session] = $this->heldPartyInARoom();

        $answer = $this->sessionController()->preview($session->getPublicId()->toString(), $this->principal($this->visitor));

        self::assertSame(200, $answer->getStatusCode(), (string) $answer->getContent());
        $preview = json_decode((string) $answer->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(['can_ask', 'Anna'], [$preview['data']['status'], $preview['data']['hostDisplayName']]);
    }

    public function testTheRoomsLinkPreviewAnswersWhileATurnHoldsThePartysRow(): void
    {
        [$session, $room] = $this->heldPartyInARoom();

        $preview = $this->roomViews()->preview($room->getPublicId(), $this->visitor);

        self::assertSame(
            [$session->getPublicId()->toString(), 'can_ask'],
            [$preview->party?->sessionId->toString(), $preview->party?->status->value],
        );
    }

    public function testATurnWaitsForTheHeldRowAndFailsAtTheLockTimeout(): void
    {
        [$session] = $this->heldPartyInARoom();

        try {
            $this->timelines()->take($session->getId(), static fn (): null => null);
            self::fail('A turn waits for the party\'s row.');
        } catch (DriverException $waited) {
            self::assertSame('55P03', $waited->getSQLState());
        }
    }

    /**
     * Anna's committed party in her room, in which she takes live part, with its row locked
     * FOR UPDATE by another transaction, as a turn locks it.
     *
     * @return array{SyncedPartySession, PartyRoom}
     */
    private function heldPartyInARoom(): array
    {
        $owner = $this->user('Anna');
        $this->visitor = $this->user('Cleo');
        $room = PartyRoom::open($owner, 'Friday films');
        new PartyRoomRepository($this->manager)->save($room);
        $session = SyncedPartySession::create($owner, PartyKind::WatchParty, roomId: $room->getId());
        new SyncedPartySessionRepository($this->manager)->save($session);
        new PartyParticipantRepository($this->manager)->save(PartyParticipant::join($owner, $session->getId()));
        $this->manager->clear();

        $this->holder->beginTransaction();
        $this->holder->executeQuery('SELECT id FROM party_sessions WHERE id = ? FOR UPDATE', [$session->getId()->toString()])->free();

        return [$session, $room];
    }

    private function user(string $name): Uuid
    {
        $id = Uuid::v4();
        $this->app->executeStatement(
            'INSERT INTO users (id, public_id, name, email, password, created_at, updated_at) VALUES (?, ?, ?, ?, ?, now(), now())',
            [$id->toString(), new PublicId()->toString(), $name, bin2hex(random_bytes(8)) . '@baander.app', 'test-only'],
        );

        return $id;
    }

    /** The production controller; its bus settles a party in a turn, as the application's does. */
    private function sessionController(): PartySessionController
    {
        $bus = new MessageBus([new HandleMessageMiddleware(new HandlersLocator([
            SettlePartyCommand::class => [new SettlePartyHandler($this->timelines())],
        ]))]);

        return new PartySessionController(
            $bus,
            $this->sessions(),
            $this->identities(),
            $this->members(),
            new DatabasePartyClock($this->app),
            $this->previews(),
            new PartyMembershipReads($this->app),
            $this->timelines(),
        );
    }

    private function roomViews(): PartyRoomViews
    {
        return new PartyRoomViews(
            new PartyRoomAccess(new PartyRoomRepository($this->manager)),
            new PartyRoomReads($this->app),
            $this->sessions(),
            $this->timelines(),
            $this->previews(),
            $this->identities(),
        );
    }

    private function previews(): PartyLinkPreviews
    {
        return new PartyLinkPreviews(
            $this->members(),
            PartyDeletionRace::guestList($this->manager),
            new PartyBarRepository($this->manager),
            new PartyJoinRequestRepository($this->manager),
            $this->identities(),
        );
    }

    private function timelines(): PartyTimelines
    {
        return PartyDeletionRace::timelines($this->manager, PartyCreationRace::transaction($this->manager, null));
    }

    private function sessions(): PartySessionService
    {
        return new PartySessionService(new SyncedPartySessionRepository($this->manager));
    }

    private function members(): PartyMemberService
    {
        return new PartyMemberService(new PartyParticipantRepository($this->manager));
    }

    private function identities(): PartyPublicIdentity
    {
        return new PartyPublicIdentity($this->app, PartyDeletionRace::itemLengths());
    }

    private function principal(Uuid $user): AuthenticatedUserIdentityInterface
    {
        return new readonly class ($user->toString()) implements AuthenticatedUserIdentityInterface {
            public function __construct(private string $id)
            {
            }

            public function getId(): string
            {
                return $this->id;
            }
        };
    }
}
