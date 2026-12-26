<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Party\Domain\Model\PartyItem;
use App\Party\Domain\Model\PartyJoinRequest;
use App\Party\Domain\Model\PartyParticipant;
use App\Party\Domain\Model\SyncedPartySession;
use App\Party\Domain\ValueObject\LeaveReason;
use App\Party\Domain\ValueObject\MediaKind;
use App\Party\Domain\ValueObject\PartyItemSnapshot;
use App\Party\Domain\ValueObject\PartyKind;
use App\Party\Infrastructure\Doctrine\Repository\PartyInvitationRepository;
use App\Party\Infrastructure\Doctrine\Repository\PartyItemRepository;
use App\Party\Infrastructure\Doctrine\Repository\PartyJoinRequestRepository;
use App\Party\Infrastructure\Doctrine\Repository\PartyParticipantRepository;
use App\Party\Infrastructure\Doctrine\Repository\SyncedPartySessionRepository;
use App\Party\Infrastructure\PartyInvitationService;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Tests\Fixtures\Party\PartyDeletionRace;
use App\Tests\Fixtures\Party\RacesAccountDeletion;
use DateTimeImmutable;
use Doctrine\DBAL\Exception\DriverException;
use PHPUnit\Framework\TestCase;

/**
 * An account deletion races the party turns, the other deletions and the ended-party purge that
 * reach the same rows, and every pair finishes: the deletion locks each party it reaches in ID
 * order before it writes, and clears the user from the party rows its foreign keys would set
 * null, so its cascades wait on no party row.
 *
 * One command waits on a row the test process holds, or on the other command, while a child
 * process runs the other over its own PostgreSQL session; pg_locks shows what each waits on
 * before the test releases its row. The production handlers, services and repositories run over
 * a disposable schema whose tables copy the migrated ones with their indexes and foreign keys,
 * whose actions fire in the migrated order.
 */
final class PartyDeletionLockOrderTest extends TestCase
{
    use RacesAccountDeletion;

    private const string PURGED_ONE = 'Deleted 1 party that ended 30 or more days ago.';

    public function testADeletionWaitsForATurnThatNamedTheUserAndThenClearsTheItemTheTurnPlayed(): void
    {
        $host = $this->user('Host');
        $departing = $this->user('Departing member');
        $party = $this->runningParty($host['id'], $host['id']);
        $this->leftMember($party, $departing['id']);
        $item = $this->playingItem($party, $departing['id'], 'Departing member');
        new PartyJoinRequestRepository($this->manager)->save(PartyJoinRequest::ask($departing['id'], $party, new DateTimeImmutable('-1 hour')));
        $request = $this->hold('party_join_requests', $departing['id'], $party);

        // The invite locks the party, plays the departing member's item out, names the member and
        // then waits to delete their lapsed request to join.
        $turn = $this->start('invite', $host['id']->toString(), $party->toString(), $departing['publicId']);
        $turnWait = $this->awaitWait($turn);
        $deletion = $this->start('delete', $departing['email']);
        $deletionWait = $this->awaitWait($deletion);
        $this->release();

        self::assertSame(['done' => true], $this->finish($turn));
        self::assertSame(['done' => true], $this->finish($deletion));
        self::assertSame(['party_join_requests ' . $request, 'party_sessions ' . $party->toString()], [$turnWait, $deletionWait], 'The deletion waits on the party the turn holds.');
        self::assertSame(['added_by' => null, 'added_by_name' => 'Departing member', 'state' => 'played'], $this->item($item));
        self::assertSame(0, $this->rowsOf('party_invitations', $departing['id']), 'The invitation the turn stored went with the account.');
    }

    public function testAnAdministratorsRemovalOfAHostBeingDeletedWaitsForTheDeletionAndFindsNoUser(): void
    {
        $host = $this->user('Host');
        $departing = $this->user('Departing host');
        $running = $this->runningParty($host['id'], $host['id']);
        $this->invite($running, $departing['id']);
        $ended = $this->endedParty(SyncedPartySession::create($departing['id'], PartyKind::WatchParty), new DateTimeImmutable('-1 day'));
        $invitation = $this->hold('party_invitations', $departing['id'], $running);

        // The deletion has deleted the user's row and waits to delete their invitation.
        $deletion = $this->start('delete', $departing['email']);
        $deletionWait = $this->awaitWait($deletion);
        $removal = $this->start('remove', $ended->toString(), $departing['publicId']);
        $removalWait = $this->awaitWait($removal);
        $this->release();

        self::assertSame(['done' => true], $this->finish($deletion));
        self::assertSame(['not_found' => 'User not found.'], $this->finish($removal));
        self::assertSame(['party_invitations ' . $invitation, 'party_sessions ' . $ended->toString()], [$deletionWait, $removalWait], 'The removal waits on the party the deletion holds.');
        self::assertSame(['exists' => true, 'host_user_id' => null], $this->party($ended));
    }

    public function testTwoDeletionsWhoseUsersQueuedTheItemsPlayingInEachOthersPartiesBothCommit(): void
    {
        $first = $this->user('First departing');
        $second = $this->user('Second departing');
        $firstParty = $this->runningParty($first['id'], $first['id'], $this->user('First stayer')['id']);
        $secondParty = $this->runningParty($second['id'], $second['id'], $this->user('Second stayer')['id']);
        $this->leftMember($firstParty, $second['id']);
        $this->leftMember($secondParty, $first['id']);
        $secondsItem = $this->playingItem($firstParty, $second['id'], 'Second departing');
        $firstsItem = $this->playingItem($secondParty, $first['id'], 'First departing');
        $host = $this->user('Host');
        $gateParty = $this->runningParty($host['id'], $host['id']);
        $this->invite($gateParty, $first['id']);
        $invitation = $this->hold('party_invitations', $first['id'], $gateParty);

        // Each deletion's leave plays out the other user's item, which its cascade then clears.
        $firstDeletion = $this->start('delete', $first['email']);
        $firstWait = $this->awaitWait($firstDeletion);
        $secondDeletion = $this->start('delete', $second['email']);
        $secondWait = $this->awaitWait($secondDeletion, advisory: true);
        $this->release();

        self::assertSame(['done' => true], $this->finish($firstDeletion));
        self::assertSame(['done' => true], $this->finish($secondDeletion));
        self::assertSame(['party_invitations ' . $invitation, 'advisory'], [$firstWait, $secondWait], 'The second deletion waits for the first\'s super admin removal lock.');
        self::assertSame(['added_by' => null, 'added_by_name' => 'Second departing', 'state' => 'played'], $this->item($secondsItem));
        self::assertSame(['added_by' => null, 'added_by_name' => 'First departing', 'state' => 'played'], $this->item($firstsItem));
    }

    public function testThePurgeSkipsAPartyTheDeletionHoldsAndPurgesItOnTheNextRun(): void
    {
        $host = $this->user('Host');
        $departing = $this->user('Departing host');
        $sessions = [SyncedPartySession::create($departing['id'], PartyKind::WatchParty), SyncedPartySession::create($host['id'], PartyKind::WatchParty)];
        usort($sessions, static fn (SyncedPartySession $one, SyncedPartySession $other): int => strcmp($one->getId()->toString(), $other->getId()->toString()));
        // The ended party sorts first and holds the user's older invitation, so a cascade over the
        // user's invitations reaches it before the running party's, in index and in heap order.
        [$endedSession, $runningSession] = $sessions;
        $endedSession->transferHost($departing['id']);
        $runningSession->transferHost($host['id']);
        $ended = $this->endedParty($endedSession, new DateTimeImmutable('-40 days'));
        $item = $this->queue($endedSession, $departing['id'], 'Departing host')->getId();
        $this->invite($ended, $departing['id']);
        $running = $this->running($runningSession, $host['id']);
        $this->invite($running, $departing['id']);
        $unrelated = $this->endedParty(SyncedPartySession::create($host['id'], PartyKind::WatchParty), new DateTimeImmutable('-41 days'));
        $invitation = $this->hold('party_invitations', $departing['id'], $running);

        $deletion = $this->start('delete', $departing['email']);
        $deletionWait = $this->awaitWait($deletion);
        $purge = $this->start('purge');
        $purgeWait = $this->awaitWaitOrExit($purge);
        $this->release();

        self::assertSame(['done' => self::PURGED_ONE], $this->finish($purge));
        self::assertSame(['done' => true], $this->finish($deletion));
        self::assertSame(['party_invitations ' . $invitation, null], [$deletionWait, $purgeWait], 'The purge passes over the party the deletion holds.');
        self::assertSame(['exists' => false, 'host_user_id' => null], $this->party($unrelated));
        self::assertSame(['exists' => true, 'host_user_id' => null], $this->party($ended));
        self::assertSame(['added_by' => null, 'added_by_name' => 'Departing host', 'state' => 'queued'], $this->item($item));

        self::assertSame(self::PURGED_ONE, PartyDeletionRace::purge($this->manager));
        self::assertSame(['exists' => false, 'host_user_id' => null], $this->party($ended));
    }

    public function testADeletionLocksTheUsersPartiesInIdOrderWhateverOrderTheirRowsAreStoredIn(): void
    {
        $departing = $this->user('Departing guest');
        $sessions = [
            SyncedPartySession::create($this->user('First host')['id'], PartyKind::WatchParty),
            SyncedPartySession::create($this->user('Second host')['id'], PartyKind::WatchParty),
        ];
        usort($sessions, static fn (SyncedPartySession $one, SyncedPartySession $other): int => strcmp($one->getId()->toString(), $other->getId()->toString()));
        // The later ID is stored first, so a scan that locked rows as it met them would wait on
        // that party before it reached the other.
        $later = $this->running($sessions[1], $sessions[1]->getHostUserId() ?? self::fail('The party has a host.'));
        $earlier = $this->running($sessions[0], $sessions[0]->getHostUserId() ?? self::fail('The party has a host.'));
        foreach ([$later, $earlier] as $party) {
            $this->invite($party, $departing['id']);
        }
        self::assertSame([$later->toString(), $earlier->toString()], $this->observer->fetchFirstColumn('SELECT id FROM party_sessions ORDER BY ctid'));
        $this->holdParty($later);

        $deletion = $this->start('delete', $departing['email']);
        $deletionWait = $this->awaitWait($deletion);
        $earlierLocked = $this->isLocked($earlier);
        $this->release();

        self::assertSame(['done' => true], $this->finish($deletion));
        self::assertSame(
            ['party_sessions ' . $later->toString(), true],
            [$deletionWait, $earlierLocked],
            'The deletion holds the earlier party while it waits for the later one.',
        );
    }

    /** A committed running party in which the members take live part, the host among them. */
    private function runningParty(Uuid $host, Uuid ...$members): Uuid
    {
        return $this->running(SyncedPartySession::create($host, PartyKind::WatchParty), ...$members);
    }

    private function running(SyncedPartySession $session, Uuid ...$members): Uuid
    {
        $this->sessions()->save($session);
        foreach ($members as $member) {
            $this->participants()->save(PartyParticipant::join($member, $session->getId()));
        }
        $this->manager->clear();

        return $session->getId();
    }

    /** A committed party that ended at the instant; its host took part until the end. */
    private function endedParty(SyncedPartySession $session, DateTimeImmutable $endedAt): Uuid
    {
        $host = $session->getHostUserId() ?? throw new \LogicException('The ended party has a host.');
        $participant = PartyParticipant::join($host, $session->getId(), $endedAt->modify('-1 hour'));
        $participant->leave(LeaveReason::PartyEnded, $endedAt);
        $session->endSession($endedAt);
        $this->sessions()->save($session);
        $this->participants()->save($participant);
        $this->manager->clear();

        return $session->getId();
    }

    /** The user took part in the party a while ago and left. */
    private function leftMember(Uuid $party, Uuid $user): void
    {
        $participant = PartyParticipant::join($user, $party, new DateTimeImmutable('-10 minutes'));
        $participant->leave(LeaveReason::Left, new DateTimeImmutable('-5 minutes'));
        $this->participants()->save($participant);
        $this->manager->clear();
    }

    /** The user's item, which the party has played for a minute and which has played to its end by now. */
    private function playingItem(Uuid $party, Uuid $addedBy, string $name): Uuid
    {
        $session = $this->sessions()->findByUuid($party) ?? throw new \LogicException('The party exists.');
        $item = $this->queue($session, $addedBy, $name);
        $started = new DateTimeImmutable('-1 minute');
        $session->cue($item, $started);
        $session->play($started);
        $this->sessions()->save($session);
        $this->manager->clear();

        return $item->getId();
    }

    private function queue(SyncedPartySession $session, Uuid $addedBy, string $name): PartyItem
    {
        $item = PartyItem::queue($session, MediaKind::Video, Uuid::v4(), $addedBy, 0, new PartyItemSnapshot(title: 'Race video', addedByName: $name));
        new PartyItemRepository($this->manager)->save($item);
        $this->manager->clear();

        return $item;
    }

    private function invite(Uuid $party, Uuid $user): void
    {
        new PartyInvitationService(new PartyInvitationRepository($this->manager))->invite($user, $party);
        $this->manager->clear();
    }

    /**
     * Holds the user's row in the table for the party until release(), so a DELETE of it waits.
     *
     * @return string the row's ID
     */
    private function hold(string $table, Uuid $user, Uuid $party): string
    {
        $this->gate->beginTransaction();
        $held = $this->gate->fetchOne(
            'SELECT id FROM ' . $table . ' WHERE user_id = ? AND session_id = ? FOR KEY SHARE',
            [$user->toString(), $party->toString()],
        );
        self::assertIsString($held);

        return $held;
    }

    /** Holds the party's row FOR UPDATE until release(), as a turn on the party does. */
    private function holdParty(Uuid $party): void
    {
        $this->gate->beginTransaction();
        $this->gate->fetchOne('SELECT id FROM party_sessions WHERE id = ? FOR UPDATE', [$party->toString()]);
    }

    /** Whether another transaction holds the party's row, asked without waiting for it. */
    private function isLocked(Uuid $party): bool
    {
        try {
            $this->observer->fetchOne('SELECT id FROM party_sessions WHERE id = ? FOR UPDATE NOWAIT', [$party->toString()]);
        } catch (DriverException $refused) {
            if ($refused->getSQLState() === '55P03') {
                return true;
            }
            throw $refused;
        }

        return false;
    }

    private function release(): void
    {
        $this->gate->rollBack();
    }

    /** @return array{added_by: ?string, added_by_name: ?string, state: string} the item as committed */
    private function item(Uuid $item): array
    {
        $row = $this->observer->fetchAssociative('SELECT added_by, added_by_name, state FROM party_items WHERE id = ?', [$item->toString()]);
        self::assertIsArray($row);

        return ['added_by' => $row['added_by'], 'added_by_name' => $row['added_by_name'], 'state' => (string) $row['state']];
    }

    /** @return array{exists: bool, host_user_id: ?string} the party as committed */
    private function party(Uuid $party): array
    {
        $host = $this->observer->fetchAssociative('SELECT host_user_id FROM party_sessions WHERE id = ?', [$party->toString()]);

        return ['exists' => $host !== false, 'host_user_id' => $host === false ? null : $host['host_user_id']];
    }

    private function rowsOf(string $table, Uuid $user): int
    {
        return (int) $this->observer->fetchOne('SELECT count(*) FROM ' . $table . ' WHERE user_id = ?', [$user->toString()]);
    }

    private function sessions(): SyncedPartySessionRepository
    {
        return new SyncedPartySessionRepository($this->manager);
    }

    private function participants(): PartyParticipantRepository
    {
        return new PartyParticipantRepository($this->manager);
    }
}
