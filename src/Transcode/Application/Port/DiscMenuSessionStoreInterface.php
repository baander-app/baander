<?php

declare(strict_types=1);

namespace App\Transcode\Application\Port;

use App\Shared\Application\Exception\ConflictException;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Transcode\Application\DTO\DiscMenu\DiscMenuInput;
use App\Transcode\Application\DTO\DiscMenu\DiscMenuSessionClaim;
use App\Transcode\Application\DTO\DiscMenu\DiscMenuSessionView;
use App\Transcode\Application\DTO\DiscMenu\DiscMenuState;
use App\Transcode\Application\DTO\DiscMenu\DiscMenuStatus;

/**
 * Private disc menu sessions. The web tier opens, reads, feeds and closes a session for its
 * owner; one media worker claims it, runs the menu runtime and publishes what it shows.
 */
interface DiscMenuSessionStoreInterface
{
    /** Opens a preparing session and closes the owner's other open sessions in the same transaction. */
    public function open(Uuid $sessionId, Uuid $ownerId, PublicId $videoPublicId): DiscMenuSessionView;

    /** The owner's session, recording that its client is still reading. Null for an unknown or another owner's session. */
    public function read(Uuid $sessionId, Uuid $ownerId): ?DiscMenuSessionView;

    /**
     * Queues one runtime command line while the session shows a menu.
     * Null for an unknown or another owner's session.
     *
     * @throws ConflictException when the session is not showing a menu
     */
    public function queueInput(Uuid $sessionId, Uuid $ownerId, string $command): ?DiscMenuSessionView;

    /** Closes the owner's session. Closing a final or unknown session changes nothing. */
    public function close(Uuid $sessionId, Uuid $ownerId): void;

    /** @return list<Uuid> preparing sessions without a live claim, oldest first */
    public function pending(int $limit): array;

    public function claim(Uuid $sessionId, string $workerToken, int $leaseSeconds): ?DiscMenuSessionClaim;

    /**
     * Extends the lease. Returns false when the session was closed, when its client stopped
     * reading for longer than the silence limit (the session then fails), or when the claim
     * was lost; the worker then stops the runtime.
     */
    public function renew(DiscMenuSessionClaim $claim, int $leaseSeconds, int $clientSilenceSeconds): bool;

    /** @return list<DiscMenuInput> commands queued after the sequence, in order */
    public function inputsAfter(DiscMenuSessionClaim $claim, int $sequence): array;

    /**
     * Stores the state under the next revision with its status and the last input sequence the
     * worker forwarded. Returns false when the claim is no longer live.
     */
    public function publish(DiscMenuSessionClaim $claim, DiscMenuStatus $status, DiscMenuState $state, int $forwardedInputSequence): bool;

    /** Ends a claimed session as content, failed or closed and releases the claim. */
    public function finish(DiscMenuSessionClaim $claim, DiscMenuStatus $status, DiscMenuState $state): void;
}
