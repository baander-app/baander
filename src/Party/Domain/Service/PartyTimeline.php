<?php

declare(strict_types=1);

namespace App\Party\Domain\Service;

use App\Party\Domain\Event\PartyItemCompleted;
use App\Party\Domain\Exception\NotAPartyMemberException;
use App\Party\Domain\Exception\PartyControlDeniedException;
use App\Party\Domain\Exception\PartyEndedException;
use App\Party\Domain\Exception\PartyItemNotFoundException;
use App\Party\Domain\Exception\PartyItemNotWaitingException;
use App\Party\Domain\Exception\PartyQueueFullException;
use App\Party\Domain\Model\PartyItem;
use App\Party\Domain\Model\PartyParticipant;
use App\Party\Domain\Model\SyncedPartySession;
use App\Party\Domain\ValueObject\DeadlineKind;
use App\Party\Domain\ValueObject\LeaveReason;
use App\Party\Domain\ValueObject\MediaKind;
use App\Party\Domain\ValueObject\MemberState;
use App\Party\Domain\ValueObject\PartyAction;
use App\Party\Domain\ValueObject\PartyKind;
use App\Party\Domain\ValueObject\PlaybackState;
use App\Party\Domain\ValueObject\SyncHealth;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use Closure;
use DateInterval;
use DateTimeImmutable;
use InvalidArgumentException;

/**
 * The rules that move one party's timeline: the deadlines that fall due, the commands members
 * send and the reports their players make.
 *
 * An instance serves one turn on a party whose row its caller holds locked. Every change takes
 * an instant from the caller, read from the database clock, and settle() applies whatever fell
 * due before that instant in instant order, each at its own instant, so the outcome does not
 * depend on when the turn ran. After each change the standing rules apply: the host role passes
 * from an away or departed host, an item starts once every following member has loaded it, a
 * hold ends once nobody holds it, and a party without members ends.
 *
 * A party is in its ready check while it is stopped on a queued current item with no state
 * deadline, idle while stopped on a finished one, and holding while paused under a hold deadline.
 */
final class PartyTimeline
{
    /** How long a new item waits for following members' players to load it. */
    public const int ITEM_START_WAIT_SECONDS = 10;

    /** The longest a buffering member holds the party. */
    public const int HOLD_SECONDS = 30;

    /** How long a party lasts once no member's lease is live. */
    public const int ABANDON_AFTER_SECONDS = 600;

    /** The most items a party's queue holds, played and skipped ones included. */
    public const int QUEUE_LIMIT = 500;

    /** @var array<string, PartyParticipant> the party's members, by user ID */
    private array $members = [];

    /** @var array<string, ?float> by item ID */
    private array $durations = [];

    /** @var array<string, bool> by user ID */
    private array $hosts = [];

    /** @var list<Uuid> the users who left the party through leave() */
    private array $departed = [];

    /** @var list<PartyItemCompleted> the items the turn played to their end */
    private array $completed = [];

    /**
     * @param list<PartyParticipant>     $members    the party's live participants, and those whose participation ended with the party
     * @param list<PartyItem>            $items      the party's queue in queue order
     * @param Closure(PartyItem): ?float $durationOf the item's length in seconds, from the catalogue; null when it has none
     * @param Closure(Uuid): bool        $mayHost    whether the user may host parties
     */
    public function __construct(
        private readonly SyncedPartySession $session,
        array $members,
        private array $items,
        private readonly Closure $durationOf,
        private readonly Closure $mayHost,
    ) {
        foreach ($members as $member) {
            $this->members[$member->getUserId()->toString()] = $member;
        }
    }

    /** Applies, in instant order, everything that fell due up to the instant, then the standing rules. */
    public function settle(DateTimeImmutable $now): void
    {
        while ($this->session->isActive()) {
            $due = $this->nextDue($now);
            if ($due === null) {
                $this->enforce($now);
                if (!$this->session->isActive() || $this->nextDue($now) === null) {
                    return;
                }

                continue;
            }

            [$at, $apply] = $due;
            $apply($at);
            $this->enforce($at);
        }
    }

    /**
     * Applies a member's command at the instant. A member without control who plays, pauses or
     * seeks steps out instead and the party carries on; the other controls refuse them.
     *
     * @throws PartyEndedException         when the party has ended
     * @throws NotAPartyMemberException    when the user takes no live part in the party
     * @throws PartyControlDeniedException when the command needs control or the host role the member lacks
     */
    public function steer(Uuid $userId, PartyAction $action, DateTimeImmutable $at, ?float $position = null, ?bool $enabled = null): void
    {
        $member = $this->liveMember($userId);

        match ($action) {
            PartyAction::StepOut => $member->stepOut(),
            PartyAction::Return => $member->returnToParty(),
            PartyAction::Play, PartyAction::Pause, PartyAction::Seek => $this->hasControl($userId)
                ? $this->control($member, $action, $at, $position)
                : $member->stepOut(),
            PartyAction::Skip, PartyAction::Start, PartyAction::CancelCountdown => $this->control(
                $this->requireControl($member),
                $action,
                $at,
                $position,
            ),
            PartyAction::SetSharedControl, PartyAction::SetWaitForEveryone => $this->changeSetting(
                $this->requireHost($member),
                $action,
                $enabled ?? throw new InvalidArgumentException('A setting needs a value.'),
            ),
        };
    }

    /**
     * Applies a sync report from one of the member's devices at the instant. Only the following
     * device speaks for the member; a member who has none yet makes the reporting device theirs.
     * Loaded, ended and buffering count only for the item the report names when it is current.
     *
     * @throws PartyEndedException      when the party has ended
     * @throws NotAPartyMemberException when the user takes no live part in the party
     */
    public function report(
        Uuid $userId,
        string $device,
        DateTimeImmutable $at,
        ?PublicId $itemId,
        SyncHealth $health,
        ?float $position,
        ?float $drift,
        bool $loaded,
        bool $ended,
    ): void {
        $member = $this->liveMember($userId);
        if (!$member->isFollowedOn($device)) {
            return;
        }

        $member->claimDevice($device);
        $member->renewLease($at);
        $member->recordSync($health, $position, $drift);

        $item = $this->currentItem();
        if ($item === null || $itemId === null || !$item->getPublicId()->equals($itemId)) {
            return;
        }

        if ($loaded) {
            $member->markItemLoaded();
        }

        $playing = $this->session->getPlaybackState() === PlaybackState::Playing;
        if ($ended && $member->isFollowing() && $playing && $this->durationOf($item) === null) {
            $this->endItem($this->session->positionAt($at), $at);

            return;
        }

        if ($health === SyncHealth::Buffering && $this->mayHold($member) && $playing && $this->holdMayStart()) {
            $this->session->pause($at);
            $this->session->scheduleStateDeadline(DeadlineKind::Hold, self::after($at, self::HOLD_SECONDS));
        }
    }

    /**
     * Makes the device the member's following device, from which they follow the party live.
     *
     * @throws PartyEndedException      when the party has ended
     * @throws NotAPartyMemberException when the user takes no live part in the party
     */
    public function follow(Uuid $userId, string $device, DateTimeImmutable $at): void
    {
        $this->liveMember($userId)->followOn($device, $at);
    }

    /** Adds a participant who joined during the turn, so the timeline counts them from now on. */
    public function admit(PartyParticipant $participant): void
    {
        $this->members[$participant->getUserId()->toString()] = $participant;
    }

    /**
     * Takes the user out of the party for the reason. The standing rules then pass the host
     * role on, or end the party when nobody is left.
     *
     * @return bool whether the user was a member
     */
    public function leave(Uuid $userId, LeaveReason $reason, DateTimeImmutable $at): bool
    {
        $member = $this->members[$userId->toString()] ?? null;
        if ($member === null || !$member->isMember()) {
            return false;
        }

        $member->leave($reason, $at);
        $this->departed[] = $userId;

        return true;
    }

    /** The place after the last item in the queue, where an added item goes. */
    public function nextQueuePosition(): int
    {
        $last = array_last($this->items);

        return $last === null ? 0 : $last->getPosition() + 1;
    }

    /**
     * Adds a live member's items to the end of the queue, in the order given.
     *
     * @param list<PartyItem> $items queued in this party from nextQueuePosition() on
     *
     * @throws PartyEndedException      when the party has ended
     * @throws NotAPartyMemberException when the user takes no live part in the party
     * @throws PartyQueueFullException  when the queue would hold more than QUEUE_LIMIT items
     */
    public function enqueue(Uuid $userId, array $items): void
    {
        $this->liveMember($userId);
        if (count($this->items) + count($items) > self::QUEUE_LIMIT) {
            throw new PartyQueueFullException(self::QUEUE_LIMIT);
        }

        $this->items = [...$this->items, ...$items];
    }

    /**
     * The host moves a waiting item to the index among the waiting items, which keep the places
     * in the queue they hold between them; an index past the last puts it last.
     *
     * @throws PartyEndedException          when the party has ended
     * @throws NotAPartyMemberException     when the user takes no live part in the party
     * @throws PartyControlDeniedException  when the user is not the party's host
     * @throws PartyItemNotFoundException   when the queue holds no such item
     * @throws PartyItemNotWaitingException when the item is current or finished
     */
    public function move(Uuid $userId, PublicId $itemId, int $index): void
    {
        $this->requireHost($this->liveMember($userId));
        $item = $this->waitingItem($itemId);
        $waiting = $this->waitingItems();
        $places = array_map(static fn (PartyItem $waiting): int => $waiting->getPosition(), $waiting);

        $order = array_values(array_filter($waiting, static fn (PartyItem $other): bool => $other !== $item));
        $others = count($order);
        $at = max(0, min($index, $others));
        array_splice($order, $at, 0, [$item]);
        foreach ($order as $place => $moved) {
            $moved->moveTo($places[$place]);
        }

        usort($this->items, static fn (PartyItem $a, PartyItem $b): int => [$a->getPosition(), $a->getId()->toString()] <=> [$b->getPosition(), $b->getId()->toString()]);
    }

    /**
     * The host takes a waiting item out of the queue.
     *
     * @return PartyItem the item taken out, for its caller to delete
     *
     * @throws PartyEndedException          when the party has ended
     * @throws NotAPartyMemberException     when the user takes no live part in the party
     * @throws PartyControlDeniedException  when the user is not the party's host
     * @throws PartyItemNotFoundException   when the queue holds no such item
     * @throws PartyItemNotWaitingException when the item is current or finished
     */
    public function remove(Uuid $userId, PublicId $itemId): PartyItem
    {
        $this->requireHost($this->liveMember($userId));
        $item = $this->waitingItem($itemId);
        $this->items = array_values(array_filter($this->items, static fn (PartyItem $other): bool => $other !== $item));

        return $item;
    }

    /** @return list<PartyItem> the queued items other than the current one, in queue order */
    public function waitingItems(): array
    {
        return array_values(array_filter($this->items, $this->isWaiting(...)));
    }

    /**
     * The host ends the party at the instant. A party that has ended stays as it is.
     *
     * @throws PartyControlDeniedException when the user is not the party's host
     */
    public function end(Uuid $userId, DateTimeImmutable $at): void
    {
        if (!$this->session->isHostedBy($userId)) {
            throw PartyControlDeniedException::host();
        }

        if ($this->session->isActive()) {
            $this->endParty($at);
        }
    }

    /**
     * An administrator ends the party at the instant, whoever hosts it, and the party records that
     * an administrator ended it. A party that has ended stays as it is.
     */
    public function endByAdministrator(DateTimeImmutable $at): void
    {
        if ($this->session->isActive()) {
            $this->endParty($at, byAdministrator: true);
        }
    }

    /**
     * The earliest instant at which anything about the party falls due: its state deadline, the
     * playing item's end, the earliest live lease expiry, or the abandon instant, the latest
     * lease expiry plus ten minutes. Null once the party has ended.
     */
    public function deadline(): ?DateTimeImmutable
    {
        if (!$this->session->isActive()) {
            return null;
        }

        $present = array_filter($this->liveMembers(), static fn (PartyParticipant $member): bool => $member->getMemberState() !== MemberState::Away);
        $candidates = [
            $this->session->getStateDeadlineAt(),
            $this->itemEndAt(),
            self::earliest(array_map(self::leaseExpiry(...), $present)),
            $this->abandonAt(),
        ];

        return array_filter($candidates) |> array_values(...) |> self::earliest(...);
    }

    public function session(): SyncedPartySession
    {
        return $this->session;
    }

    /** @return list<PartyParticipant> the party's live participants and those whose participation ended with the party */
    public function members(): array
    {
        return array_values(array_filter($this->members, static fn (PartyParticipant $member): bool => $member->isMember()));
    }

    /** @return list<PartyParticipant> every participation the turn holds, including those that left in it */
    public function participations(): array
    {
        return array_values($this->members);
    }

    /** @return list<PartyItem> */
    public function items(): array
    {
        return $this->items;
    }

    /** @return list<Uuid> the users who left the party through leave() */
    public function departed(): array
    {
        return $this->departed;
    }

    /** @return list<PartyItemCompleted> the items the turn played to their end, each with the members who followed it then */
    public function completed(): array
    {
        return $this->completed;
    }

    public function member(Uuid $userId): ?PartyParticipant
    {
        return $this->members[$userId->toString()] ?? null;
    }

    public function currentItem(): ?PartyItem
    {
        $current = $this->session->getCurrentItemId();
        if ($current === null) {
            return null;
        }

        foreach ($this->items as $item) {
            if ($item->getId()->equals($current)) {
                return $item;
            }
        }

        return null;
    }

    public function durationOf(PartyItem $item): ?float
    {
        $key = $item->getId()->toString();
        if (!array_key_exists($key, $this->durations)) {
            $this->durations[$key] = ($this->durationOf)($item);
        }

        return $this->durations[$key];
    }

    /**
     * What members see of the party: a change to it advances the party's revision. Lease
     * renewals and reported positions are left out, as members do not see them.
     *
     * @return array<string, mixed>
     */
    public function visibleState(): array
    {
        $session = $this->session;

        return [
            'host' => $session->getHostUserId()?->toString(),
            'controlShared' => $session->isControlShared(),
            'waitForEveryone' => $session->waitsForEveryone(),
            'item' => $session->getCurrentItemId()?->toString(),
            'playState' => $session->getPlaybackState(),
            'anchorPosition' => $session->getAnchorPosition(),
            'anchorAt' => $session->getAnchorAt()?->format('U.u'),
            'deadlineKind' => $session->getStateDeadlineKind(),
            'deadlineAt' => $session->getStateDeadlineAt()?->format('U.u'),
            'endedAt' => $session->getEndedAt()?->format('U.u'),
            'members' => array_map(static fn (PartyParticipant $member): array => [
                $member->isLive(),
                $member->getLeaveReason(),
                $member->getMemberState(),
                $member->getSyncHealth(),
                $member->hasLoadedItem(),
            ], $this->members),
            'items' => array_map(static fn (PartyItem $item): array => [$item->getId()->toString(), $item->getItemState()], $this->items),
        ];
    }

    /** The seconds a countdown to the next item runs in a party of the kind. */
    public static function countdownSeconds(PartyKind $kind): int
    {
        return match ($kind) {
            PartyKind::WatchParty => 10,
            PartyKind::Jam => 3,
        };
    }

    private function changeSetting(PartyParticipant $host, PartyAction $action, bool $enabled): void
    {
        $host->returnToParty();
        match ($action) {
            PartyAction::SetSharedControl => $this->session->shareControl($enabled),
            PartyAction::SetWaitForEveryone => $this->session->setWaitForEveryone($enabled),
            default => throw new InvalidArgumentException('Not a party setting.'),
        };
    }

    private function control(PartyParticipant $member, PartyAction $action, DateTimeImmutable $at, ?float $position): void
    {
        $member->returnToParty();

        match ($action) {
            PartyAction::Play => $this->play($at, $position),
            PartyAction::Pause => $this->pause($at),
            PartyAction::Seek => $this->seek($at, $position ?? throw new InvalidArgumentException('A seek needs a position.')),
            PartyAction::Skip => $this->skip($at),
            PartyAction::Start => $this->start($at),
            PartyAction::CancelCountdown => $this->cancelCountdown(),
            default => throw new InvalidArgumentException('Not a playback control.'),
        };
    }

    private function play(DateTimeImmutable $at, ?float $position): void
    {
        match ($this->session->getPlaybackState()) {
            PlaybackState::Stopped => $this->start($at),
            PlaybackState::Paused => $this->resume($at, $position),
            PlaybackState::Playing => $position === null ? null : $this->session->seek($position, $at),
        };
    }

    private function pause(DateTimeImmutable $at): void
    {
        $deadline = $this->session->getStateDeadlineKind();
        if ($this->session->getPlaybackState() === PlaybackState::Playing) {
            $this->session->pause($at);
        } elseif ($deadline === DeadlineKind::Hold || $deadline === DeadlineKind::ItemStart) {
            $this->session->clearStateDeadline();
            $this->session->pause($at);
        }
    }

    private function seek(DateTimeImmutable $at, float $position): void
    {
        if ($this->currentItem()?->isQueued() !== true) {
            return;
        }

        $this->session->seek($position, $at);
    }

    /** Starts the item the party stands on: the current item in its ready check, otherwise the next queued one. */
    private function start(DateTimeImmutable $at): void
    {
        $deadline = $this->session->getStateDeadlineKind();
        if ($deadline === DeadlineKind::ItemStart) {
            $this->session->clearStateDeadline();
            $this->session->play($at);

            return;
        }

        if ($this->session->getPlaybackState() !== PlaybackState::Stopped) {
            return;
        }

        if ($deadline === null && $this->currentItem()?->isQueued() === true) {
            $this->awaitItemStart($at);

            return;
        }

        $this->session->clearStateDeadline();
        $this->startNextItem($at);
    }

    private function skip(DateTimeImmutable $at): void
    {
        $item = $this->currentItem();
        if ($item?->isQueued() === true) {
            $item->markSkipped();
        }

        $this->session->clearStateDeadline();
        if (!$this->startNextItem($at)) {
            $this->session->stop($this->session->positionAt($at), $at);
        }
    }

    private function cancelCountdown(): void
    {
        if ($this->session->getStateDeadlineKind() === DeadlineKind::Countdown) {
            $this->session->clearStateDeadline();
        }
    }

    private function resume(DateTimeImmutable $at, ?float $position = null): void
    {
        if ($this->session->getStateDeadlineKind() === DeadlineKind::Hold) {
            $this->session->clearStateDeadline();
        }

        $this->session->play($at, $position);
    }

    /**
     * The earliest thing due at or before the instant, with the instant it fell due at.
     *
     * @return array{DateTimeImmutable, Closure(DateTimeImmutable): void}|null
     */
    private function nextDue(DateTimeImmutable $now): ?array
    {
        $candidates = [];
        $deadline = $this->session->getStateDeadlineAt();
        if ($deadline !== null) {
            $candidates[] = [$deadline, $this->onStateDeadline(...)];
        }

        $itemEnd = $this->itemEndAt();
        if ($itemEnd !== null) {
            $candidates[] = [$itemEnd, function (DateTimeImmutable $at): void {
                $this->endItem($this->durationOf($this->currentItem() ?? throw new \LogicException('A playing party has a current item.')) ?? 0.0, $at);
            }];
        }

        foreach ($this->liveMembers() as $member) {
            if ($member->getMemberState() !== MemberState::Away) {
                $candidates[] = [self::leaseExpiry($member), static function () use ($member): void {
                    $member->markAway();
                }];
            }
        }

        $abandon = $this->abandonAt();
        if ($abandon !== null) {
            $candidates[] = [$abandon, $this->endParty(...)];
        }

        $due = null;
        foreach ($candidates as $candidate) {
            if ($candidate[0] <= $now && ($due === null || $candidate[0] < $due[0])) {
                $due = $candidate;
            }
        }

        return $due;
    }

    private function onStateDeadline(DateTimeImmutable $at): void
    {
        $kind = $this->session->getStateDeadlineKind();
        $this->session->clearStateDeadline();

        match ($kind) {
            DeadlineKind::ItemStart => $this->session->play($at),
            DeadlineKind::Countdown => $this->startNextItem($at),
            DeadlineKind::Hold => $this->releaseHold($at),
            DeadlineKind::TailEnd => $this->endItem($this->session->positionAt($at), $at),
            null => null,
        };
    }

    /** The hold ran its full length: the members still buffering spend their hold on this item and catch up. */
    private function releaseHold(DateTimeImmutable $at): void
    {
        foreach ($this->liveMembers() as $member) {
            if ($this->mayHold($member) && $member->getSyncHealth() === SyncHealth::Buffering) {
                $member->spendHold();
                $member->recordSync(SyncHealth::CatchingUp, $member->getReportedPosition(), $member->getReportedDrift());
            }
        }

        $this->session->play($at);
    }

    /**
     * The current item ends at the position: it is played, and the party ends in its tail, counts
     * down to the next queued item, or stays idle on the finished one.
     */
    private function endItem(float $position, DateTimeImmutable $at): void
    {
        $item = $this->currentItem();
        if ($item?->isQueued() === true) {
            $item->markPlayed();
            $this->recordCompletion($item, $at);
        }

        $this->session->clearStateDeadline();
        $this->session->stop($position, $at);

        if ($this->session->getHostUserId() === null) {
            $this->endParty($at);

            return;
        }

        if ($this->nextQueuedItem() !== null) {
            $this->session->scheduleStateDeadline(
                DeadlineKind::Countdown,
                self::after($at, self::countdownSeconds($this->session->getKind())),
            );
        }
    }

    /** An item nobody followed at its end, or whose media is gone, leaves nothing to record. */
    private function recordCompletion(PartyItem $item, DateTimeImmutable $at): void
    {
        $media = $item->getMediaId();
        $followers = array_values(array_filter($this->liveMembers(), static fn (PartyParticipant $member): bool => $member->isFollowing()));
        if ($media === null || $followers === []) {
            return;
        }

        $video = $item->getMediaKind() === MediaKind::Video;
        $this->completed[] = new PartyItemCompleted(
            sessionId: $this->session->getId(),
            itemId: $item->getId(),
            videoId: $video ? $media : null,
            songId: $video ? null : $media,
            followerIds: array_map(static fn (PartyParticipant $member): Uuid => $member->getUserId(), $followers),
            occurredAt: $at,
        );
    }

    /**
     * Cues the next queued item and waits for players to load it; items whose media is gone are
     * passed over as skipped.
     *
     * @return bool whether an item was cued
     */
    private function startNextItem(DateTimeImmutable $at): bool
    {
        $next = $this->nextQueuedItem();
        if ($next === null) {
            return false;
        }

        $this->session->cue($next, $at);
        foreach ($this->liveMembers() as $member) {
            $member->startItem();
        }
        $this->awaitItemStart($at);

        return true;
    }

    private function awaitItemStart(DateTimeImmutable $at): void
    {
        $this->session->scheduleStateDeadline(DeadlineKind::ItemStart, self::after($at, self::ITEM_START_WAIT_SECONDS));
    }

    /** The first queued item after the current one in queue order whose media still exists. */
    private function nextQueuedItem(): ?PartyItem
    {
        $current = $this->session->getCurrentItemId();
        foreach ($this->items as $item) {
            if (!$item->isQueued() || ($current !== null && $item->getId()->equals($current))) {
                continue;
            }

            if ($item->isUnavailable()) {
                $item->markSkipped();

                continue;
            }

            return $item;
        }

        return null;
    }

    private function isWaiting(PartyItem $item): bool
    {
        $current = $this->session->getCurrentItemId();

        return $item->isQueued() && ($current === null || !$item->getId()->equals($current));
    }

    private function waitingItem(PublicId $itemId): PartyItem
    {
        $item = array_find($this->items, static fn (PartyItem $item): bool => $item->getPublicId()->equals($itemId))
            ?? throw new PartyItemNotFoundException();

        return $this->isWaiting($item) ? $item : throw new PartyItemNotWaitingException();
    }

    /** The standing rules, applied at the instant after every change. */
    private function enforce(DateTimeImmutable $at): void
    {
        if (!$this->session->isActive()) {
            return;
        }

        if ($this->liveMembers() === []) {
            $this->endParty($at);

            return;
        }

        $this->passHostRole($at);
        if (!$this->session->isActive()) {
            return;
        }

        $deadline = $this->session->getStateDeadlineKind();
        if ($deadline === DeadlineKind::ItemStart && $this->everyFollowingMemberLoaded()) {
            $this->session->clearStateDeadline();
            $this->session->play($at);
        }

        if ($deadline === DeadlineKind::Hold && (!$this->session->waitsForEveryone() || !$this->anyMemberHolds())) {
            $this->resume($at);
        }

        $this->scheduleTail();
    }

    /**
     * Passes the host role from a host who left, or who is away while a present member may host,
     * to the earliest-joined present member who may host. An away host keeps the role while no
     * present member may host. A party nobody may host plays out its item while it plays or
     * holds it, and otherwise ends.
     */
    private function passHostRole(DateTimeImmutable $at): void
    {
        $host = $this->session->getHostUserId();
        $hostMember = $host === null ? null : $this->members[$host->toString()] ?? null;
        $hostLive = $hostMember?->isLive() === true;
        if ($hostLive && $hostMember->getMemberState() !== MemberState::Away) {
            return;
        }

        $successor = $this->earliestPresentHost($at);
        if ($successor !== null) {
            $this->session->transferHost($successor->getUserId());

            return;
        }

        if ($hostLive) {
            return;
        }

        if ($host !== null) {
            $this->session->releaseHost();
        }
        if (!$this->playsOn()) {
            $this->endParty($at);
        }
    }

    /** Whether the party plays or holds its current item: a party in its tail plays it out. */
    private function playsOn(): bool
    {
        return $this->session->getPlaybackState() === PlaybackState::Playing
            || $this->session->getStateDeadlineKind() === DeadlineKind::Hold;
    }

    /** A party without a host ends when its playing item does; the item's end is its tail deadline. */
    private function scheduleTail(): void
    {
        $deadline = $this->session->getStateDeadlineKind();
        if ($this->session->getHostUserId() !== null) {
            if ($deadline === DeadlineKind::TailEnd) {
                $this->session->clearStateDeadline();
            }

            return;
        }

        $itemEnd = $this->itemEndAt();
        if ($deadline === null && $itemEnd !== null) {
            $this->session->scheduleStateDeadline(DeadlineKind::TailEnd, $itemEnd);
        }
    }

    /** Present means a live lease at the instant, so a lease that runs out at the same instant as the host's does not count. */
    private function earliestPresentHost(DateTimeImmutable $at): ?PartyParticipant
    {
        $candidates = array_filter(
            $this->liveMembers(),
            fn (PartyParticipant $member): bool => $member->getMemberState() !== MemberState::Away
                && $member->isPresentAt($at)
                && !$this->session->isHostedBy($member->getUserId()),
        );
        usort($candidates, static fn (PartyParticipant $a, PartyParticipant $b): int => $a->getJoinedAt() <=> $b->getJoinedAt());

        foreach ($candidates as $candidate) {
            if ($this->mayHost($candidate->getUserId())) {
                return $candidate;
            }
        }

        return null;
    }

    private function mayHost(Uuid $userId): bool
    {
        $key = $userId->toString();

        return $this->hosts[$key] ??= ($this->mayHost)($userId);
    }

    private function endParty(DateTimeImmutable $at, bool $byAdministrator = false): void
    {
        $this->session->endSession($at, $byAdministrator);
        foreach ($this->liveMembers() as $member) {
            $member->leave(LeaveReason::PartyEnded, $at);
        }
    }

    private function everyFollowingMemberLoaded(): bool
    {
        foreach ($this->liveMembers() as $member) {
            if ($member->isFollowing() && !$member->hasLoadedItem()) {
                return false;
            }
        }

        return true;
    }

    private function anyMemberHolds(): bool
    {
        foreach ($this->liveMembers() as $member) {
            if ($this->mayHold($member) && $member->getSyncHealth() === SyncHealth::Buffering) {
                return true;
            }
        }

        return false;
    }

    /** Whether the member's buffering holds the party: they follow it and have a full hold left on this item. */
    private function mayHold(PartyParticipant $member): bool
    {
        return $this->session->waitsForEveryone() && $member->isFollowing() && !$member->hasSpentHold();
    }

    /** A hold starts only over plain playback or the tail, not over another state deadline. */
    private function holdMayStart(): bool
    {
        $deadline = $this->session->getStateDeadlineKind();

        return $deadline === null || $deadline === DeadlineKind::TailEnd;
    }

    private function hasControl(Uuid $userId): bool
    {
        return $this->session->isHostedBy($userId)
            || ($this->session->isControlShared() && $this->session->getHostUserId() !== null);
    }

    private function requireControl(PartyParticipant $member): PartyParticipant
    {
        return $this->hasControl($member->getUserId()) ? $member : throw PartyControlDeniedException::control();
    }

    private function requireHost(PartyParticipant $member): PartyParticipant
    {
        return $this->session->isHostedBy($member->getUserId()) ? $member : throw PartyControlDeniedException::host();
    }

    /**
     * @throws PartyEndedException
     * @throws NotAPartyMemberException
     */
    private function liveMember(Uuid $userId): PartyParticipant
    {
        if (!$this->session->isActive()) {
            throw new PartyEndedException();
        }

        $member = $this->members[$userId->toString()] ?? null;

        return $member?->isLive() === true ? $member : throw new NotAPartyMemberException();
    }

    /** @return list<PartyParticipant> */
    private function liveMembers(): array
    {
        return array_values(array_filter($this->members, static fn (PartyParticipant $member): bool => $member->isLive()));
    }

    /** When the playing item reaches its catalogue duration; null while not playing or without a duration. */
    private function itemEndAt(): ?DateTimeImmutable
    {
        $item = $this->currentItem();
        $anchorAt = $this->session->getAnchorAt();
        if ($item === null || $anchorAt === null || $this->session->getPlaybackState() !== PlaybackState::Playing) {
            return null;
        }

        $duration = $this->durationOf($item);

        return $duration === null ? null : self::after($anchorAt, max(0.0, $duration - $this->session->getAnchorPosition()));
    }

    /** Ten minutes after the latest lease of a live member runs out. */
    private function abandonAt(): ?DateTimeImmutable
    {
        $latest = null;
        foreach ($this->liveMembers() as $member) {
            $expiry = self::leaseExpiry($member);
            $latest = $latest === null || $expiry > $latest ? $expiry : $latest;
        }

        return $latest === null ? null : self::after($latest, self::ABANDON_AFTER_SECONDS);
    }

    /** A participation stored without a lease counts as one that ran out when they joined. */
    private static function leaseExpiry(PartyParticipant $member): DateTimeImmutable
    {
        return $member->getLeaseExpiresAt() ?? $member->getJoinedAt();
    }

    /** @param list<DateTimeImmutable> $instants */
    private static function earliest(array $instants): ?DateTimeImmutable
    {
        $earliest = null;
        foreach ($instants as $instant) {
            $earliest = $earliest === null || $instant < $earliest ? $instant : $earliest;
        }

        return $earliest;
    }

    /** The instant the seconds after the given one, to the microsecond. */
    private static function after(DateTimeImmutable $at, float $seconds): DateTimeImmutable
    {
        $micros = (int) round($seconds * 1_000_000);
        $interval = new DateInterval('PT0S');
        $interval->s = intdiv($micros, 1_000_000);
        $interval->f = ($micros % 1_000_000) / 1_000_000;

        return $at->add($interval);
    }
}
