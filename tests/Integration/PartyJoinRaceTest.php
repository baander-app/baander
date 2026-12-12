<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Party\Domain\Model\PartyParticipant;
use App\Party\Domain\Model\SyncedPartySession;
use App\Party\Domain\ValueObject\PartyKind;
use App\Party\Infrastructure\Doctrine\Repository\PartyInvitationRepository;
use App\Party\Infrastructure\Doctrine\Repository\PartyParticipantRepository;
use App\Party\Infrastructure\Doctrine\Repository\SyncedPartySessionRepository;
use App\Party\Infrastructure\PartyInvitationService;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Tests\Fixtures\Party\PartyCreationRace;
use App\Tests\Fixtures\Party\PartyJoinRace;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManager;
use PHPUnit\Framework\TestCase;

/**
 * Joins race other joins by the same user, the party's end, and the joiner's or invitee's account
 * going away, and each pair settles on locks: a user takes live part in one party at most, an
 * ended party keeps no live participant, a disabled account joins nothing, and an invitee deleted
 * meanwhile is not found.
 *
 * The test process holds one command's transaction open after its writes while a child process
 * runs the other over its own PostgreSQL session; pg_locks shows when the child waits. The
 * production handlers, services and repositories run over the production mapping in a disposable
 * schema, whose tables copy the migrated ones with their indexes but no foreign keys.
 */
final class PartyJoinRaceTest extends TestCase
{
    private Connection $writer;
    private Connection $observer;
    private EntityManager $manager;
    private string $schema;

    protected function setUp(): void
    {
        if (!getenv('OUTBOX_TEST_DATABASE_URL')) {
            self::markTestSkipped('Set OUTBOX_TEST_DATABASE_URL to a disposable PostgreSQL database.');
        }

        $this->schema = 'party_join_' . (random_bytes(8) |> bin2hex(...));
        $this->observer = PartyCreationRace::connect('public');
        self::assertSame('read committed', $this->observer->fetchOne('SHOW default_transaction_isolation'));
        $this->observer->executeStatement('CREATE SCHEMA ' . $this->schema);
        foreach (PartyJoinRace::TABLES as $table) {
            $this->observer->executeStatement('CREATE TABLE ' . $this->schema . '.' . $table . ' (LIKE public.' . $table . ' INCLUDING ALL)');
        }
        // A copied index gets a generated name; a refused second live participation is recognized by the migrated one.
        $copied = $this->observer->fetchOne(
            "SELECT indexname FROM pg_indexes WHERE schemaname = ? AND tablename = 'party_participants' AND indexdef LIKE 'CREATE UNIQUE INDEX%WHERE (left_at IS NULL)'",
            [$this->schema],
        );
        self::assertIsString($copied);
        $this->observer->executeStatement('ALTER INDEX ' . $this->schema . '.' . $copied . ' RENAME TO uniq_party_participants_live');
        $this->writer = PartyCreationRace::connect($this->schema);
        $this->manager = PartyCreationRace::entityManager($this->writer);
    }

    protected function tearDown(): void
    {
        if (isset($this->writer)) {
            while ($this->writer->isTransactionActive()) {
                $this->writer->rollBack();
            }
            $this->writer->close();
        }
        if (isset($this->observer)) {
            $this->observer->executeStatement('DROP SCHEMA IF EXISTS ' . $this->schema . ' CASCADE');
            $this->observer->close();
        }
    }

    public function testOfTwoJoinsByOneUserToTwoPartiesOneSucceedsAndTheOtherIsAskedToLeaveFirst(): void
    {
        $joiner = $this->user();
        $first = $this->party($this->user(), $joiner);
        $second = $this->party($this->user(), $joiner);

        $child = null;
        PartyJoinRace::join($this->manager, $joiner, $first, function () use (&$child, $joiner, $second): void {
            // This join has written its live participation, but not committed it: the other
            // finds no party elsewhere and waits on the live-participation index.
            $child = PartyJoinRace::start($this->schema, 'join', $joiner->toString(), $second->toString());
            $this->awaitLockWait($child);
        });
        self::assertNotNull($child);

        self::assertSame(['refused' => 'party_in_another_party'], $this->finish($child));
        self::assertSame([$first->toString()], $this->liveParties($joiner));
    }

    public function testAJoinWaitingOnThePartysEndIsRefusedAsEndedAndLeavesNoLiveParticipant(): void
    {
        $host = $this->user();
        $joiner = $this->user();
        $party = $this->party($host, $joiner);

        $child = null;
        PartyJoinRace::end($this->manager, $host, $party, function () use (&$child, $joiner, $party): void {
            $child = PartyJoinRace::start($this->schema, 'join', $joiner->toString(), $party->toString());
            $this->awaitLockWait($child);
        });
        self::assertNotNull($child);

        self::assertSame(['refused' => 'party_ended'], $this->finish($child));
        self::assertSame(0, $this->liveParticipants($party));
    }

    public function testAnEndWaitingOnAJoinEndsTheNewParticipationToo(): void
    {
        $host = $this->user();
        $joiner = $this->user();
        $party = $this->party($host, $joiner);

        $child = null;
        PartyJoinRace::join($this->manager, $joiner, $party, function () use (&$child, $host, $party): void {
            $child = PartyJoinRace::start($this->schema, 'end', $host->toString(), $party->toString());
            $this->awaitLockWait($child);
        });
        self::assertNotNull($child);

        self::assertSame(['done' => true], $this->finish($child));
        self::assertSame(0, $this->liveParticipants($party));
        self::assertSame('party_ended', $this->observer->fetchOne(
            'SELECT left_reason FROM ' . $this->schema . '.party_participants WHERE session_id = ? AND user_id = ?',
            [$party->toString(), $joiner->toString()],
        ));
    }

    public function testAJoinWaitingOnTheJoinersDisableIsDeniedAndAddsNoParticipant(): void
    {
        $joiner = $this->user();
        $party = $this->party($this->user(), $joiner);

        $this->writer->beginTransaction();
        $this->writer->executeStatement('UPDATE users SET disabled = true WHERE id = ?', [$joiner->toString()]);
        $child = PartyJoinRace::start($this->schema, 'join', $joiner->toString(), $party->toString());
        $this->awaitLockWait($child);
        $this->writer->commit();

        self::assertSame(['denied' => 'This account cannot join parties.'], $this->finish($child));
        self::assertSame([], $this->liveParties($joiner));
    }

    public function testADisableWaitingOnAJoinSeesTheNewParticipation(): void
    {
        $joiner = $this->user();
        $party = $this->party($this->user(), $joiner);

        $child = null;
        PartyJoinRace::join($this->manager, $joiner, $party, function () use (&$child, $joiner): void {
            // The join holds the joiner's row FOR SHARE, which the departure's FOR NO KEY UPDATE waits on.
            $child = PartyJoinRace::start($this->schema, 'disable', $joiner->toString());
            $this->awaitLockWait($child);
        });
        self::assertNotNull($child);

        self::assertSame(['live' => 1], $this->finish($child));
    }

    public function testAnInviteeDeletedWhileTheInviteWaitsIsNotFoundAndGetsNoInvitation(): void
    {
        $host = $this->user();
        $invitee = $this->user();
        $party = $this->party($host);
        $inviteePublicId = (string) $this->observer->fetchOne('SELECT public_id FROM ' . $this->schema . '.users WHERE id = ?', [$invitee->toString()]);

        $this->writer->beginTransaction();
        $this->writer->executeStatement('DELETE FROM users WHERE id = ?', [$invitee->toString()]);
        // The invite resolves the public ID while the deletion is uncommitted, then waits on the row.
        $child = PartyJoinRace::start($this->schema, 'invite', $host->toString(), $party->toString(), $inviteePublicId);
        $this->awaitLockWait($child);
        $this->writer->commit();

        self::assertSame(['not_found' => 'User not found.'], $this->finish($child));
        self::assertSame(0, (int) $this->observer->fetchOne(
            'SELECT count(*) FROM ' . $this->schema . '.party_invitations WHERE user_id = ?',
            [$invitee->toString()],
        ));
    }

    /** A committed, enabled account with no address of note. */
    private function user(): Uuid
    {
        $id = Uuid::v4();
        $this->observer->executeStatement(
            'INSERT INTO ' . $this->schema . '.users (id, public_id, name, email, password, created_at, updated_at) VALUES (?, ?, ?, ?, ?, now(), now())',
            [$id->toString(), new PublicId()->toString(), 'Party racer', bin2hex(random_bytes(8)) . '@baander.app', 'test-only'],
        );

        return $id;
    }

    /** A committed party in which its host takes part, with an invitation for the host and each guest. */
    private function party(Uuid $host, Uuid ...$guests): Uuid
    {
        $session = SyncedPartySession::create($host, PartyKind::WatchParty);
        new SyncedPartySessionRepository($this->manager)->save($session);
        new PartyParticipantRepository($this->manager)->save(PartyParticipant::join($host, $session->getId()));
        $invitations = new PartyInvitationService(new PartyInvitationRepository($this->manager));
        foreach ([$host, ...$guests] as $user) {
            $invitations->invite($user, $session->getId());
        }
        $this->manager->clear();

        return $session->getId();
    }

    /** @return list<string> the parties the user takes live part in, as committed */
    private function liveParties(Uuid $user): array
    {
        return $this->observer->fetchFirstColumn(
            'SELECT session_id FROM ' . $this->schema . '.party_participants WHERE user_id = ? AND left_at IS NULL',
            [$user->toString()],
        );
    }

    private function liveParticipants(Uuid $party): int
    {
        return (int) $this->observer->fetchOne(
            'SELECT count(*) FROM ' . $this->schema . '.party_participants WHERE session_id = ? AND left_at IS NULL',
            [$party->toString()],
        );
    }

    /** @param array{process: resource, output: resource, application: string} $child */
    private function awaitLockWait(array $child): void
    {
        $deadline = microtime(true) + 5;
        while (true) {
            $this->observer->executeQuery('SELECT pg_stat_clear_snapshot()')->free();
            $waiting = $this->observer->fetchOne(
                'SELECT 1 FROM pg_stat_activity activity JOIN pg_locks waiting ON waiting.pid = activity.pid AND NOT waiting.granted'
                . ' WHERE activity.application_name = ?',
                [$child['application']],
            );
            if ($waiting !== false) {
                return;
            }
            if (microtime(true) > $deadline || !proc_get_status($child['process'])['running']) {
                rewind($child['output']);
                self::fail('The racing command must wait on a lock: ' . stream_get_contents($child['output']));
            }
            usleep(1000);
        }
    }

    /**
     * @param array{process: resource, output: resource, application: string} $child
     *
     * @return array<string, mixed>
     */
    private function finish(array $child): array
    {
        $deadline = microtime(true) + 10;
        while (proc_get_status($child['process'])['running']) {
            if (microtime(true) > $deadline) {
                proc_terminate($child['process'], 9);
                self::fail('The racing command did not finish after the lock was released.');
            }
            usleep(1000);
        }
        rewind($child['output']);
        $result = (string) stream_get_contents($child['output']);
        fclose($child['output']);
        self::assertSame(0, proc_close($child['process']), $result);

        $decoded = json_decode($result, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        return $decoded;
    }
}
