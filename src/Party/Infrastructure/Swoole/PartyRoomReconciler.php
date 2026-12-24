<?php

declare(strict_types=1);

namespace App\Party\Infrastructure\Swoole;

use App\Party\Application\Command\SettlePartyCommand;
use App\Party\Application\DTO\PartyTurnResult;
use App\Party\Application\Port\PartyMemberPortInterface;
use App\Party\Application\Port\PartyPublicIdentityPortInterface;
use App\Party\Application\Port\PartySessionPortInterface;
use App\Party\Domain\Model\PartyParticipant;
use App\Party\Domain\ValueObject\PartyNotice;
use App\Shared\Application\Port\LivePartyRoomsPortInterface;
use App\Shared\Application\Port\PartySocketInterface;
use App\Shared\Application\Port\ServerDrainStateInterface;
use App\Shared\Application\Port\WorkerTimerInterface;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Infrastructure\Logging\PollingQueryLogFilter;
use App\Shared\Infrastructure\Logging\TickFailureLog;
use Closure;
use Psr\Log\LoggerInterface;
use Swoole\Timer;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Container\CoWrapper;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Event\WorkerStartedEvent;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Event\WorkerStoppedEvent;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

/**
 * Brings every party's live room up to date with the parties as stored, whichever process
 * changed them. A party's live room holds its members' sockets and ends with the party; it is
 * not a PartyRoom, the named room its owner starts parties in.
 *
 * A request inside a web worker pushes its own change at once (LivePartyRoomListener). A
 * console command in another container, a scheduler job and a deadline that falls due with
 * no request push nothing, and this tick delivers what they changed. Each run:
 *
 * - takes every socket whose user no longer takes a live part in the party out of its room,
 *   after sending the user the notice for the recorded leave reason, and tells the sockets
 *   left in the room that reason; the members of a party that ended are told whether an
 *   administrator ended it, and the room of a party that ended or no longer exists is emptied;
 * - settles every party whose deadline_at has passed, through SettlePartyCommand;
 * - sends the room the party's state when its revision is newer than the last one this
 *   worker sent there. The revisions are kept in this worker's memory, so after a start the
 *   first run sends every running party once. A change that LivePartyRoomListener already
 *   sent, also one a settle here made, reaches the room once more; clients keep the state
 *   with the highest revision, and reload the party over HTTP after every reconnect.
 *
 * The timer runs in HTTP worker 0 only, the first time one interval after the worker starts.
 * Task workers and the other HTTP workers start nothing. The timer is cleared when the worker
 * stops, and the drain clears it when the worker exits (DrainWorkerExitSubscriber calls stop()
 * through WorkerTimerInterface). Each tick runs in a coroutine the swoole bundle does not
 * manage and uses the database connection, so it releases its pooled services first
 * (CoWrapper::defer()). A tick that finds this worker's previous tick still running logs a
 * warning and returns, and once the server drains, ticks do nothing.
 *
 * A party or a departed user that fails is logged at error level and left to the next tick,
 * so it keeps no other party waiting; no run throws past the tick.
 */
final class PartyRoomReconciler implements EventSubscriberInterface, WorkerTimerInterface
{
    private const int INTERVAL_MILLISECONDS = 1000;

    private ?int $timerId = null;
    private bool $ticking = false;

    /** @var array<string, int> by party ID: the revision last sent to the party's room */
    private array $sent = [];

    private readonly TickFailureLog $failures;

    /** The container passes the CoWrapper and the drain state; they are optional only for tests. */
    public function __construct(
        private readonly PartySessionPortInterface $sessions,
        private readonly PartyMemberPortInterface $members,
        private readonly PartyPublicIdentityPortInterface $identities,
        private readonly LivePartyRoomsPortInterface $rooms,
        private readonly PartySocketInterface $parties,
        private readonly MessageBusInterface $commandBus,
        private readonly LoggerInterface $logger,
        private readonly ?CoWrapper $coWrapper = null,
        private readonly ?ServerDrainStateInterface $drain = null,
    ) {
        $this->failures = new TickFailureLog(
            $logger,
            'Party room reconciliation failed; the next tick runs it again.',
            'Party room reconciliation works again.',
        );
    }

    public static function getSubscribedEvents(): array
    {
        return [
            WorkerStartedEvent::NAME => 'onWorkerStarted',
            WorkerStoppedEvent::NAME => 'onWorkerStopped',
        ];
    }

    public function onWorkerStarted(WorkerStartedEvent $event): void
    {
        if ($event->getServer()->taskworker || $event->getWorkerId() !== 0 || $this->timerId !== null) {
            return;
        }

        $this->sent = [];
        $timerId = Timer::tick(self::INTERVAL_MILLISECONDS, function (): void {
            $this->tick();
        });
        // Native Swoole may return false; usable timer ids are positive.
        if ($timerId < 1) {
            error_log('[PartyRoomReconciler] Worker 0 could not start the party room reconciliation timer');

            return;
        }
        $this->timerId = $timerId;
    }

    public function onWorkerStopped(WorkerStoppedEvent $event): void
    {
        $this->stop();
    }

    public function stop(): void
    {
        if ($this->timerId === null) {
            return;
        }

        Timer::clear($this->timerId);
        $this->timerId = null;
    }

    /** One reconciliation run; public for the timer callback and tests. */
    public function tick(): void
    {
        $this->coWrapper?->defer();
        if ($this->drain?->isDraining() === true) {
            return;
        }
        if ($this->ticking) {
            $this->logger->warning('Party room reconciliation tick skipped: the previous tick is still running.');

            return;
        }

        $this->ticking = true;
        try {
            $this->dropDepartedSockets();
            $this->sendNewRevisions();
            $this->failures->succeeded();
        } catch (\Throwable $e) {
            $this->failures->failed($e);
        } finally {
            $this->ticking = false;
        }
    }

    private function dropDepartedSockets(): void
    {
        $occupants = $this->rooms->occupants();
        if ($occupants === []) {
            return;
        }

        $participations = array_map(Uuid::fromString(...), array_keys($occupants)) |> $this->participationsByParty(...);
        foreach ($occupants as $partyId => $users) {
            $inParty = $participations[$partyId] ?? [];
            $departed = array_filter(
                $users,
                static fn (Uuid $user): bool => ($inParty[$user->toString()] ?? null)?->isLive() !== true,
            );
            if ($departed === []) {
                continue;
            }

            try {
                $this->drop(Uuid::fromString($partyId), array_values($departed), $inParty);
            } catch (\Throwable $e) {
                $this->logDropFailure($partyId, $e);
            }
        }
    }

    /**
     * Tells each departed user why they left, then takes their sockets out of the room. The room
     * of a party that ended, where nobody takes part any more, or that no longer exists, empties.
     *
     * @param list<Uuid>                      $departed
     * @param array<string, PartyParticipant> $participations the party's participations, by user ID
     */
    private function drop(Uuid $partyId, array $departed, array $participations): void
    {
        $party = $this->sessions->findByUuid($partyId);
        if ($party === null) {
            $this->rooms->close($partyId);

            return;
        }

        foreach ($departed as $userId) {
            try {
                $reason = ($participations[$userId->toString()] ?? null)?->getLeaveReason();
                $notice = $reason === null ? null : PartyNotice::forLeave($reason, $party);
                if ($notice !== null) {
                    $this->rooms->notify($userId, $party->getPublicId(), $notice->value);
                }
                if ($party->isActive()) {
                    $this->rooms->removeMember($partyId, $userId, $party->getPublicId(), $this->identities->userPublicId($userId), $reason?->value);
                }
            } catch (\Throwable $e) {
                $this->logDropFailure($partyId->toString(), $e);
            }
        }

        if (!$party->isActive()) {
            $this->rooms->close($partyId);
        }
    }

    private function logDropFailure(string $partyId, \Throwable $failure): void
    {
        $this->logger->error('A departed party member\'s sockets did not leave the party\'s room; the next tick tries again.', [
            'session_id' => $partyId,
            'exception' => $failure,
        ]);
    }

    private function sendNewRevisions(): void
    {
        $running = [];
        foreach (PollingQueryLogFilter::run($this->sessions->findRunning(...)) as $party) {
            $key = $party['id']->toString();
            $running[$key] = true;
            try {
                $this->bringUpToDate($party['id'], $party['revision'], $party['due']);
            } catch (\Throwable $e) {
                $this->logger->error('A party\'s live room was not brought up to date; the next tick tries again.', [
                    'session_id' => $key,
                    'exception' => $e,
                ]);
            }
        }

        $this->sent = array_intersect_key($this->sent, $running);
    }

    private function bringUpToDate(Uuid $partyId, int $revision, bool $due): void
    {
        $key = $partyId->toString();
        if ($due) {
            $revision = $this->settle($partyId);
        }
        if (isset($this->sent[$key]) && $revision <= $this->sent[$key]) {
            return;
        }

        $this->rooms->broadcastState($partyId, fn (): Closure => $this->parties->state($partyId));
        $this->sent[$key] = $revision;
    }

    /** @return int the party's revision once everything due is applied */
    private function settle(Uuid $partyId): int
    {
        $result = $this->commandBus->dispatch(new SettlePartyCommand($partyId))->last(HandledStamp::class)?->getResult();

        return $result instanceof PartyTurnResult
            ? $result->session->getRevision()
            : throw new \UnexpectedValueException('The settle handler answered no turn.');
    }

    /**
     * @param list<Uuid> $partyIds
     *
     * @return array<string, array<string, PartyParticipant>> by party ID, then by user ID
     */
    private function participationsByParty(array $partyIds): array
    {
        $byParty = [];
        foreach ($this->members->findBySessions($partyIds) as $participation) {
            $byParty[$participation->getSessionId()->toString()][$participation->getUserId()->toString()] = $participation;
        }

        return $byParty;
    }
}
