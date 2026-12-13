<?php

declare(strict_types=1);

namespace App\Tests\Fixtures\Party;

use App\Party\Application\Command\EndPartySessionCommand;
use App\Party\Application\Command\InvitePartyMemberCommand;
use App\Party\Application\Command\JoinPartySessionCommand;
use App\Party\Application\CommandHandler\EndPartySessionHandler;
use App\Party\Application\CommandHandler\InvitePartyMemberHandler;
use App\Party\Application\CommandHandler\JoinPartySessionHandler;
use App\Party\Application\Exception\PartyRefusedException;
use App\Party\Application\Service\PartyGuestList;
use App\Party\Application\Service\PartyTimelines;
use App\Party\Infrastructure\Doctrine\DatabasePartyClock;
use App\Party\Infrastructure\Doctrine\PartyCommandReceipts;
use App\Party\Infrastructure\Doctrine\PartyUserLocks;
use App\Party\Infrastructure\Doctrine\Repository\PartyBarRepository;
use App\Party\Infrastructure\Doctrine\Repository\PartyInvitationRepository;
use App\Party\Infrastructure\Doctrine\Repository\PartyItemRepository;
use App\Party\Infrastructure\Doctrine\Repository\PartyJoinRequestRepository;
use App\Party\Infrastructure\Doctrine\Repository\PartyRoomMemberRepository;
use App\Party\Infrastructure\Doctrine\Repository\PartyParticipantRepository;
use App\Party\Infrastructure\Doctrine\Repository\SyncedPartySessionRepository;
use App\Party\Infrastructure\PartyInvitationService;
use App\Party\Infrastructure\PartyMemberService;
use App\Party\Infrastructure\PartyPublicIdentity;
use App\Party\Infrastructure\PartySessionService;
use App\Shared\Application\Exception\NotFoundException;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Tests\Unit\Party\Application\PartySettings;
use Doctrine\ORM\EntityManager;
use Psr\Log\NullLogger;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * The production join, invite and end over one disposable schema, shared by PartyJoinRaceTest
 * and the child process it runs (party-join.php) as a second PostgreSQL session. The server's
 * party settings are the production definitions over in-memory stores.
 */
final class PartyJoinRace
{
    /** The tables the commands read and write; copies of the migrated ones carry their indexes but no foreign keys. */
    public const array TABLES = ['users', 'party_sessions', 'party_items', 'party_participants', 'party_invitations', 'party_bars', 'party_join_requests'];

    /** @param (callable(): void)|null $beforeCommit Runs inside the join's transaction, after its writes */
    public static function join(EntityManager $manager, Uuid $user, Uuid $party, ?callable $beforeCommit = null): void
    {
        ['join' => $handler] = self::handlers($manager, $beforeCommit);

        $handler(new JoinPartySessionCommand($user, $party));
    }

    /** @param (callable(): void)|null $beforeCommit Runs inside the invite's transaction, after its writes */
    public static function invite(EntityManager $manager, Uuid $host, Uuid $party, PublicId $user, ?callable $beforeCommit = null): void
    {
        ['invite' => $handler] = self::handlers($manager, $beforeCommit);

        $handler(new InvitePartyMemberCommand($party, $host, $user));
    }

    /** @param (callable(): void)|null $beforeCommit Runs inside the end's transaction, after its writes */
    public static function end(EntityManager $manager, Uuid $host, Uuid $party, ?callable $beforeCommit = null): void
    {
        ['end' => $handler] = self::handlers($manager, $beforeCommit);

        $handler(new EndPartySessionCommand($party, $host));
    }

    /**
     * Runs the command and answers how it ended: `done`, or the refusal's code, the not-found
     * message or the denial's message.
     *
     * @param \Closure(): void $command
     *
     * @return array<string, string|true>
     */
    public static function outcome(\Closure $command): array
    {
        try {
            $command();
        } catch (PartyRefusedException $refused) {
            return ['refused' => (string) $refused->details['reason']];
        } catch (NotFoundException $missing) {
            return ['not_found' => $missing->getMessage()];
        } catch (AccessDeniedException $denied) {
            return ['denied' => $denied->getMessage()];
        }

        return ['done' => true];
    }

    /**
     * Starts the child session, which runs the command and prints its outcome.
     *
     * @return array{process: resource, output: resource, application: string}
     */
    public static function start(string $schema, string $command, string ...$arguments): array
    {
        $application = 'party_join_' . (random_bytes(6) |> bin2hex(...));
        $output = tmpfile();
        if ($output === false) {
            throw new \RuntimeException('Cannot create the child\'s output.');
        }
        $process = proc_open(
            [PHP_BINARY, __DIR__ . '/party-join.php', $schema, $application, $command, ...$arguments],
            [0 => ['file', '/dev/null', 'r'], 1 => $output, 2 => $output],
            $pipes,
        );
        if (!is_resource($process)) {
            fclose($output);
            throw new \RuntimeException('Cannot start the child.');
        }

        return ['process' => $process, 'output' => $output, 'application' => $application];
    }

    /**
     * @param (callable(): void)|null $beforeCommit
     *
     * @return array{join: JoinPartySessionHandler, invite: InvitePartyMemberHandler, end: EndPartySessionHandler}
     */
    private static function handlers(EntityManager $manager, ?callable $beforeCommit): array
    {
        $settings = new PartySettings();
        $connection = $manager->getConnection();
        $sessions = new PartySessionService(new SyncedPartySessionRepository($manager));
        $members = new PartyMemberService(new PartyParticipantRepository($manager));
        $invitations = new PartyInvitationService(new PartyInvitationRepository($manager));
        $userLocks = new PartyUserLocks($connection);
        $durations = PartyCreationRace::unknownLengths();
        $events = new EventDispatcher();
        $transaction = PartyCreationRace::transaction($manager, $beforeCommit);
        $timelines = new PartyTimelines(
            $sessions,
            $members,
            new PartyItemRepository($manager),
            new DatabasePartyClock($connection),
            $durations,
            $settings->hosting(),
            new PartyCommandReceipts($manager),
            $transaction,
            $events,
        );
        $guestList = new PartyGuestList(
            $invitations,
            new PartyBarRepository($manager),
            new PartyJoinRequestRepository($manager),
            $userLocks,
            new PartyPublicIdentity($connection, $durations),
            $events,
            new PartyRoomMemberRepository($manager),
        );

        return [
            'join' => new JoinPartySessionHandler($timelines, $members, $events, $settings->limits(), $sessions, $userLocks, $guestList),
            'invite' => new InvitePartyMemberHandler($timelines, $guestList, $events),
            'end' => new EndPartySessionHandler($timelines, new NullLogger()),
        ];
    }
}
