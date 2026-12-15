<?php

declare(strict_types=1);

namespace App\Transcode\Application\Port;

use App\Shared\Application\Exception\ConflictException;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Transcode\Application\DTO\DiscMenu\DiscMenuControl;
use App\Transcode\Application\DTO\DiscMenu\DiscMenuInput;
use App\Transcode\Application\DTO\DiscMenu\DiscMenuSessionClaim;
use App\Transcode\Application\DTO\DiscMenu\DiscMenuSessionView;
use App\Transcode\Application\DTO\DiscMenu\DiscMenuState;
use App\Transcode\Application\DTO\DiscMenu\DiscMenuStatus;

/**
 * Private disc menu sessions, one per player. The web tier opens, reads, feeds and closes a
 * session for its owner and the playback client that opened it; another owner's or another
 * client's session answers as an unknown one. One media worker claims a session, runs the menu
 * runtime and publishes what it shows.
 */
interface DiscMenuSessionStoreInterface
{
    /**
     * Opens a preparing session for the player. The caller's transaction has closed the player's open
     * session first, as the transcode session share does when it makes room for the menu; the unique
     * index of open sessions refuses a second one.
     */
    public function open(Uuid $sessionId, Uuid $ownerId, Uuid $clientId, PublicId $videoPublicId): DiscMenuSessionView;

    /** The player's session, recording that its client is still reading. Null for an unknown or another player's session. */
    public function read(Uuid $sessionId, Uuid $ownerId, Uuid $clientId): ?DiscMenuSessionView;

    /**
     * The watched sessions whose revision is above the one the player last received, recording
     * for each watched open session that its client is still reading. A session that is unknown
     * or belongs to another owner or client is left out.
     *
     * @param array<string, array{owner: Uuid, client: Uuid, revision: int}> $watched by session ID
     *
     * @return list<DiscMenuSessionView>
     */
    public function changedSince(array $watched): array;

    /**
     * Queues one runtime command line while the session's status accepts the control.
     * Null for an unknown or another player's session.
     *
     * @throws ConflictException when the session's status does not accept the control
     */
    public function queueInput(Uuid $sessionId, Uuid $ownerId, Uuid $clientId, DiscMenuControl $control): ?DiscMenuSessionView;

    /** Closes the player's session. Closing a final or unknown session changes nothing. */
    public function close(Uuid $sessionId, Uuid $ownerId, Uuid $clientId): void;

    /**
     * The given sessions whose files a media worker may still write: a preparing session, which a
     * worker may claim at any moment, and a session under a live claim. A lapsed menu or title is
     * never claimed again, and a final or unknown session has no worker.
     *
     * @param list<Uuid> $sessionIds
     *
     * @return list<Uuid>
     */
    public function retainingFiles(array $sessionIds): array;

    /** @return list<Uuid> preparing sessions without a live claim, oldest first */
    public function pending(int $limit): array;

    public function claim(Uuid $sessionId, string $workerToken, int $leaseSeconds): ?DiscMenuSessionClaim;

    /**
     * Extends the lease. Returns false when the session was closed, when its client stopped
     * reading for longer than the silence limit or its menu waited ten minutes for input (the
     * session then fails), or when the claim was lost; the worker then stops the runtime.
     */
    public function renew(DiscMenuSessionClaim $claim, int $leaseSeconds, int $clientSilenceSeconds): bool;

    /** @return list<DiscMenuInput> commands queued after the sequence, in order */
    public function inputsAfter(DiscMenuSessionClaim $claim, int $sequence): array;

    /**
     * Stores the state under the next revision with its status and the last input sequence the
     * worker forwarded. Returns false when the claim is no longer live.
     */
    public function publish(DiscMenuSessionClaim $claim, DiscMenuStatus $status, DiscMenuState $state, int $forwardedInputSequence): bool;

    /** Ends a claimed session as failed or closed and releases the claim. */
    public function finish(DiscMenuSessionClaim $claim, DiscMenuStatus $status, DiscMenuState $state): void;

    /**
     * Fails up to the limit of menus and titles whose worker stopped renewing its lease, as a read by
     * their player would: with the same message, keeping what they showed, under the next revision.
     * Answers how many it failed. A session another transaction holds is left to that transaction or
     * the next call.
     */
    public function failLapsedSessions(int $limit): int;

    /**
     * Deletes up to the limit of sessions that became failed or closed more than a day ago, oldest
     * first, and answers how many it deleted. An open session stays at any age.
     */
    public function deleteFinal(int $limit): int;
}
