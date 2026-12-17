<?php

declare(strict_types=1);

namespace App\Transcode\Application\Port;

use App\Shared\Domain\Model\Uuid;
use App\Transcode\Application\DTO\HeldTranscodeSession;
use DateTimeImmutable;

/**
 * The video sessions each user holds, transcode sessions and disc menu sessions, and the video
 * executions and menu runtimes that occupy the slots, for a start that needs room.
 */
interface TranscodeSessionSharePort
{
    /**
     * Serializes the session starts of one user until the transaction ends. Taken first in the
     * transaction, before any row lock. Requires an open transaction.
     */
    public function lockUser(Uuid $userId): void;

    /**
     * The user's held sessions, oldest sign of life first.
     *
     * @return list<HeldTranscodeSession>
     */
    public function heldBy(Uuid $userId): array;

    /**
     * The video slots work a start can make room in occupies: media worker children of video
     * executions, encodes and copies, and of disc menus on a slot, whether or not their work still
     * runs, until the worker reaps them; the video slots the worker withholds for its children
     * without one; and, without a child yet, video executions that wait for a slot within their
     * admission deadline and disc menu runtimes that wait for one while their player reads. A
     * download child's slot is free: the worker takes it back for the live work that needs it.
     */
    public function occupiedVideoSlots(): int;

    /**
     * The video slots occupied by work other than the given sessions, for the slot wait of a start:
     * the count of occupiedVideoSlots(), with the audio copies that fill shared copy slots under
     * remux, less the children and waiting executions of the given sessions.
     *
     * @param list<Uuid> $sessions sessions whose work does not count
     */
    public function occupiedVideoSlotsBesides(array $sessions): int;

    /**
     * The held session with the oldest sign of life whose execution or menu runtime occupies a video
     * slot, if that sign of life is no later than the given instant.
     *
     * @param list<Uuid> $excluding sessions that are not candidates
     */
    public function oldestSlotHolder(DateTimeImmutable $silentSince, array $excluding): ?HeldTranscodeSession;

    /**
     * Locks the transcode session's execution and then its row, and reads it again under those locks.
     *
     * @return HeldTranscodeSession|null null when the session no longer counts toward its user's share
     */
    public function lock(Uuid $sessionId): ?HeldTranscodeSession;

    /**
     * Locks the disc menu session's row and reads it again under the lock.
     *
     * @return HeldTranscodeSession|null null when the session is no longer open
     */
    public function lockDiscMenu(Uuid $sessionId): ?HeldTranscodeSession;

    /**
     * Ends a locked session. A transcode session releases its job without cancelling it, as stale
     * session expiry does; a disc menu session closes, and its media worker stops the runtime.
     */
    public function end(HeldTranscodeSession $session): void;
}
