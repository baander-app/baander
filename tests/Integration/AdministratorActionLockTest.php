<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Auth\Application\Exception\UserNotFoundException;
use App\Auth\Application\Service\AdminUserSettings;
use App\Auth\Application\Service\UserLookup;
use App\Auth\Infrastructure\Doctrine\AdministratorActionStore;
use App\Party\Application\Command\DeletePartyRoomCommand;
use App\Party\Application\Command\EndPartySessionCommand;
use App\Party\Application\CommandHandler\DeletePartyRoomHandler;
use App\Party\Application\CommandHandler\EndPartySessionHandler;
use App\Party\Application\Service\PartyRoomAccess;
use App\Party\Application\Settings\PartySettingDefinitions;
use App\Party\Domain\Model\PartyParticipant;
use App\Party\Domain\Model\PartyRoom;
use App\Party\Domain\Model\SyncedPartySession;
use App\Party\Domain\ValueObject\PartyKind;
use App\Party\Infrastructure\Doctrine\Repository\PartyParticipantRepository;
use App\Party\Infrastructure\Doctrine\Repository\PartyRoomMemberRepository;
use App\Party\Infrastructure\Doctrine\Repository\PartyRoomRepository;
use App\Party\Infrastructure\Doctrine\Repository\SyncedPartySessionRepository;
use App\Shared\Application\Actor;
use App\Shared\Application\Port\AdministratorAction;
use App\Shared\Application\Port\AdministratorActionsInterface;
use App\Shared\Application\Port\SystemSettingStoreInterface;
use App\Shared\Application\Service\SettingDefinitionRegistry;
use App\Shared\Application\Service\SettingValueParser;
use App\Shared\Application\Service\SystemSettings;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Tests\Fixtures\Auth\SuperAdminRemovalRace;
use App\Tests\Fixtures\Party\PartyCreationRace;
use App\Tests\Fixtures\Party\PartyDeletionRace;
use App\Tests\Fixtures\Party\RacesAccountDeletion;
use App\UserPreference\Application\CommandHandler\ResetUserSettingHandler;
use App\UserPreference\Application\CommandHandler\SetUserSettingHandler;
use App\UserPreference\Application\Service\UserSettingsReader;
use App\UserPreference\Infrastructure\Doctrine\UserSettingRepository;
use App\UserPreference\Infrastructure\UserSettingsContract;
use DateTimeImmutable;
use Doctrine\DBAL\Exception\DriverException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * An administrator's action races the deletion of an account that its record names. The deletion
 * locks the account and then waits for the rows its cascade reaches, and the record waits for the
 * account. An action that already holds such a row would therefore deadlock with it, so it locks
 * the accounts first.
 *
 * Each test starts the deletion in a child process after the action has written and before it
 * records, the widest gap between the two. The production handlers and repositories run over
 * PartyDeletionRace's disposable schema.
 */
final class AdministratorActionLockTest extends TestCase
{
    use RacesAccountDeletion;

    /** @param 'set'|'reset' $change */
    #[TestWith(['set'])]
    #[TestWith(['reset'])]
    public function testTheDeletionOfAMemberWaitsForAChangeOfTheirSettingBeforeItLocksAnythingElse(string $change): void
    {
        $administrator = $this->user('Administrator');
        $member = $this->user('Member');
        $party = $this->runningParty($member['id']);
        $this->settings($this->store())->set(Actor::CLI, $member['publicId'], PartySettingDefinitions::MAY_HOST, false);
        $this->writer->executeStatement('DELETE FROM administrator_actions');

        $deletion = null;
        $seen = [];
        $settings = $this->settings($this->store(beforeRecord: function () use ($member, $party, &$deletion, &$seen): void {
            $deletion = $this->start('delete', $member['email']);
            $seen = [$this->awaitWait($deletion), $this->isLocked('party_sessions', $party)];
        }));
        match ($change) {
            'set' => $settings->set($administrator['id']->toString(), $member['publicId'], PartySettingDefinitions::MAY_HOST, true),
            'reset' => $settings->reset($administrator['id']->toString(), $member['publicId'], PartySettingDefinitions::MAY_HOST),
        };

        self::assertNotNull($deletion);
        self::assertSame(['done' => true], $this->finish($deletion));
        self::assertSame(['users ' . $member['id']->toString(), false], $seen, 'The deletion waits for the account and holds no party yet.');
        self::assertSame([['user_setting_changed', false, $administrator['id']->toString(), null]], $this->records());
    }

    public function testTheDeletionOfAnAdministratorWaitsForTheirDeletionOfARoomThatRemembersThem(): void
    {
        $owner = $this->user('Owner');
        $administrator = $this->user('Administrator');
        $room = PartyRoom::open($owner['id'], 'Friday films');
        new PartyRoomRepository($this->manager)->save($room);
        new PartyRoomMemberRepository($this->manager)->remember($room->getId(), $administrator['id'], new DateTimeImmutable());
        $this->manager->clear();

        $deletion = null;
        $wait = null;
        $rooms = new PartyRoomRepository($this->manager);
        $actions = $this->store(beforeRecord: function () use ($administrator, &$deletion, &$wait): void {
            $deletion = $this->start('delete', $administrator['email']);
            $wait = $this->awaitWait($deletion);
        });
        new DeletePartyRoomHandler(new PartyRoomAccess($rooms), $rooms, $actions, PartyCreationRace::transaction($this->manager, null), new NullLogger())(
            new DeletePartyRoomCommand($room->getPublicId(), $administrator['id'], byAdministrator: true),
        );

        self::assertNotNull($deletion);
        self::assertSame(['done' => true], $this->finish($deletion));
        self::assertSame('users ' . $administrator['id']->toString(), $wait);
        self::assertSame([['party_room_deleted', false, null, $owner['id']->toString()]], $this->records());
    }

    public function testTheDeletionOfAHostWaitsForThePartyThatAnAdministratorEnds(): void
    {
        $administrator = $this->user('Administrator');
        $host = $this->user('Host');
        $party = $this->runningParty($host['id']);

        $deletion = null;
        $wait = null;
        $actions = $this->store(beforeRecord: function () use ($host, &$deletion, &$wait): void {
            $deletion = $this->start('delete', $host['email']);
            $wait = $this->awaitWait($deletion);
        });
        $this->end($party, $administrator['id'], $actions);

        self::assertNotNull($deletion);
        self::assertSame(['done' => true], $this->finish($deletion));
        self::assertSame('party_sessions ' . $party->toString(), $wait);
        self::assertSame([['party_ended', false, $administrator['id']->toString(), null]], $this->records());
    }

    public function testARecordThatWaitedForTheDeletionOfItsAdministratorIsStoredWithoutThem(): void
    {
        $administrator = $this->user('Administrator');
        $this->gate->beginTransaction();
        $this->gate->executeStatement('DELETE FROM users WHERE id = ?', [$administrator['id']->toString()]);

        $recording = $this->start('record', $administrator['id']->toString());
        $wait = $this->awaitWait($recording);
        $this->gate->commit();

        self::assertSame(['done' => true], $this->finish($recording));
        self::assertSame('users ' . $administrator['id']->toString(), $wait);
        self::assertSame([['party_ended', false, null, null]], $this->records());
    }

    public function testAChangeThatFailsAfterItsRecordLeavesNeither(): void
    {
        $member = $this->user('Member');
        $failing = $this->store(afterRecord: static fn () => throw new \RuntimeException('The rest of the transaction failed.'));

        $this->assertFails(fn () => $this->settings($failing)->set(Actor::CLI, $member['publicId'], PartySettingDefinitions::MAY_HOST, false));

        self::assertSame([], $this->records());
        self::assertSame(0, $this->settingsOf($member['id']));
    }

    public function testAPartysEndThatFailsAfterItsRecordLeavesThePartyRunningWithoutOne(): void
    {
        $party = $this->runningParty($this->user('Host')['id']);
        $failing = $this->store(afterRecord: static fn () => throw new \RuntimeException('The rest of the transaction failed.'));

        $this->assertFails(fn () => $this->end($party, null, $failing));

        self::assertSame([], $this->records());
        self::assertNull($this->observer->fetchOne('SELECT ended_at FROM party_sessions WHERE id = ?', [$party->toString()]));
    }

    /** Otherwise both could read the same old value, and the later record would name one it did not replace. */
    public function testChangesForOneUserTakeTurns(): void
    {
        $member = $this->user('Member');
        $refusal = null;
        $actions = $this->store(beforeRecord: function () use ($member, &$refusal): void {
            $this->gate->executeStatement("SET lock_timeout = '200ms'");
            $this->gate->beginTransaction();
            try {
                new AdministratorActionStore($this->gate)->holdAccounts(Actor::CLI, $member['id']);
            } catch (DriverException $refused) {
                $refusal = $refused->getSQLState();
            } finally {
                $this->gate->rollBack();
            }
        });

        $this->settings($actions)->set(Actor::CLI, $member['publicId'], PartySettingDefinitions::MAY_HOST, false);

        self::assertSame('55P03', $refusal, 'A second change waits for the first one.');
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testAChangeForAMemberWhoseAccountWasJustDeletedIsRefused(bool $set): void
    {
        $member = $this->user('Member');
        $settings = $this->settings($this->store(beforeHold: function () use ($member): void {
            $this->gate->executeStatement('DELETE FROM users WHERE id = ?', [$member['id']->toString()]);
        }));

        try {
            $set
                ? $settings->set(Actor::CLI, $member['publicId'], PartySettingDefinitions::MAY_HOST, false)
                : $settings->reset(Actor::CLI, $member['publicId'], PartySettingDefinitions::MAY_HOST);
            self::fail('A change for a deleted account must be refused.');
        } catch (UserNotFoundException) {
        }

        self::assertSame([], $this->records());
    }

    /** An account deletion holds the records that name the account until it commits. */
    public function testThePurgeSkipsARecordThatAnotherSessionHolds(): void
    {
        $store = new AdministratorActionStore($this->writer);
        $this->writer->transactional(static fn () => $store->record(AdministratorAction::PartyEnded, Actor::CLI));
        $this->writer->executeStatement("UPDATE administrator_actions SET occurred_at = now() - INTERVAL '2 years'");
        $this->gate->beginTransaction();
        $this->gate->executeQuery('SELECT id FROM administrator_actions FOR UPDATE')->free();
        // This process holds the record itself, so a purge that waited for it would never return.
        $this->writer->executeStatement("SET lock_timeout = '2s'");

        self::assertSame(0, $store->purgeExpired());
        $this->gate->rollBack();
        self::assertSame(1, $store->purgeExpired());
    }

    /**
     * The store, which runs the given steps around its own.
     *
     * @param (\Closure(): void)|null $beforeHold
     * @param (\Closure(): void)|null $beforeRecord
     * @param (\Closure(): void)|null $afterRecord
     */
    private function store(?\Closure $beforeHold = null, ?\Closure $beforeRecord = null, ?\Closure $afterRecord = null): AdministratorActionsInterface
    {
        $nothing = static function (): void {
        };

        return new class (new AdministratorActionStore($this->writer), $beforeHold ?? $nothing, $beforeRecord ?? $nothing, $afterRecord ?? $nothing) implements AdministratorActionsInterface {
            /**
             * @param \Closure(): void $beforeHold
             * @param \Closure(): void $beforeRecord
             * @param \Closure(): void $afterRecord
             */
            public function __construct(
                private readonly AdministratorActionStore $store,
                private readonly \Closure $beforeHold,
                private readonly \Closure $beforeRecord,
                private readonly \Closure $afterRecord,
            ) {
            }

            public function holdAccounts(string $actor, Uuid $affectedUser): bool
            {
                ($this->beforeHold)();

                return $this->store->holdAccounts($actor, $affectedUser);
            }

            public function record(AdministratorAction $action, string $actor, ?Uuid $affectedUser = null, ?PublicId $subject = null, array $details = []): void
            {
                ($this->beforeRecord)();
                $this->store->record($action, $actor, $affectedUser, $subject, $details);
                ($this->afterRecord)();
            }
        };
    }

    /** @param \Closure(): mixed $change */
    private function assertFails(\Closure $change): void
    {
        try {
            $change();
            self::fail('The failure must reach the caller.');
        } catch (\RuntimeException $failure) {
            self::assertSame('The rest of the transaction failed.', $failure->getMessage());
        }
    }

    private function end(Uuid $party, ?Uuid $administrator, AdministratorActionsInterface $actions): void
    {
        new EndPartySessionHandler(PartyDeletionRace::timelines($this->manager, PartyCreationRace::transaction($this->manager, null)), $actions, new NullLogger())(
            new EndPartySessionCommand($party, $administrator, byAdministrator: true),
        );
    }

    private function settingsOf(Uuid $user): int
    {
        return (int) $this->observer->fetchOne('SELECT count(*) FROM user_settings WHERE user_id = ?', [$user->toString()]);
    }

    private function settings(AdministratorActionsInterface $actions): AdminUserSettings
    {
        $definitions = new SettingDefinitionRegistry([new PartySettingDefinitions()]);
        $stored = new UserSettingRepository($this->writer);
        $transaction = PartyCreationRace::transaction($this->manager, null);
        $reader = new UserSettingsReader($definitions, $stored, new SystemSettings($definitions, self::createStub(SystemSettingStoreInterface::class)));

        return new AdminUserSettings(
            new UserLookup(SuperAdminRemovalRace::users($this->manager)),
            new UserSettingsContract(
                $reader,
                new SetUserSettingHandler($reader, new SettingValueParser(), $stored, $transaction, []),
                new ResetUserSettingHandler($reader, $stored, $transaction, []),
            ),
            $actions,
            $transaction,
            new NullLogger(),
        );
    }

    /** A committed running party that the user hosts and takes part in. */
    private function runningParty(Uuid $host): Uuid
    {
        $session = SyncedPartySession::create($host, PartyKind::WatchParty);
        new SyncedPartySessionRepository($this->manager)->save($session);
        new PartyParticipantRepository($this->manager)->save(PartyParticipant::join($host, $session->getId()));
        $this->manager->clear();

        return $session->getId();
    }

    /** Whether another transaction holds the row, asked without waiting for it. */
    private function isLocked(string $table, Uuid $id): bool
    {
        try {
            $this->observer->fetchOne('SELECT id FROM ' . $table . ' WHERE id = ? FOR UPDATE NOWAIT', [$id->toString()]);
        } catch (DriverException $refused) {
            return $refused->getSQLState() === '55P03' ? true : throw $refused;
        }

        return false;
    }

    /** @return list<array{string, bool, ?string, ?string}> the committed records: action, by the console, actor and affected user */
    private function records(): array
    {
        return array_map(
            static fn (array $row): array => [(string) $row[0], (bool) $row[1], $row[2], $row[3]],
            $this->observer->fetchAllNumeric('SELECT action, by_console, actor_user_id, affected_user_id FROM administrator_actions ORDER BY occurred_at'),
        );
    }
}
