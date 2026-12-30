<?php

declare(strict_types=1);

namespace App\Session\Application\Port;

use App\Session\Domain\Model\ListeningSession\ListeningSession;

/** Storage operations share the transaction port's connection. No external delivery runs here. */
interface PlaybackStoreInterface
{
    public function lockSession(string $userId): ListeningSession;
    public function saveSession(ListeningSession $session): void;
    /**
     * Retire only an unavailable browser, TV or mobile runner with a durable, fenced acknowledgement that it is
     * silent: of a pause, a quiesce, a stop, or a start that wanted the paused state.
     * Commands settled as never effective since that acknowledgement do not count against it, and
     * neither do queue edits and changes of volume or rate, which cannot start or move playback. The session must
     * stand at the revision the acknowledgement, the last such settlement or the last such edit left.
     */
    public function retireConfirmedPausedBrowser(ListeningSession $session): bool;
    /** Retire only an unavailable browser, TV or mobile runner that last reported itself stopped, with no command or transfer outstanding. */
    public function retireConfirmedStoppedBrowser(ListeningSession $session): bool;
    /**
     * The registration's optional page identity is stored with the new incarnation and returned with its row.
     *
     * @param array<string,mixed> $input
     * @return array<string,mixed>
     */
    public function register(string $userId, array $input): array;
    /** @return array<string,mixed> The incarnation with its destination's public identity, kind, capabilities and availability. */
    public function endpoint(string $userId, string $incarnationId, ?string $capability = null): array;
    /** Record that the runner may have acted on a command it was shown and has not answered. Presence is not renewed. */
    public function markRunnerUnknown(string $incarnationId): void;
    /** @return array<string,mixed>|null The open transfer, with whether the registrations of its target and its source still hold as `target_available` and `source_available`. */
    public function currentTransfer(string $sessionId): ?array;
    /** @param array<string,mixed> $transfer */
    public function saveTransfer(array $transfer): void;
    /**
     * The title that the request of a transfer brought, as the target was asked to prepare it; null
     * for a transfer of what the session holds.
     *
     * @return array<string,mixed>|null
     */
    public function transferredTitle(string $sessionId, string $requestId): ?array;
    /** @param array<string,mixed> $command */
    public function insertCommand(array $command): void;
    /** @return array<string,mixed> */
    public function command(string $userId, string $commandId): array;
    /** @return array{id:string,request_id:string,outcome:?string,rejection_reason:?string}|null */
    public function requestedCommand(string $sessionId, string $requestId): ?array;
    public function acknowledgeCommand(string $commandId, string $outcome, ?string $rejectionReason = null): void;
    /** @return array{id:string,request_id:string,state:string,rejection_reason:?string}|null */
    public function requestedTransfer(string $sessionId, string $requestId): ?array;
    public function cancelCommands(string $attemptId): void;
    /**
     * Close the attempt's unanswered commands as never effective: they cannot have changed their runner.
     * The session revision the settlement leaves is recorded with them.
     */
    public function settleNeverEffective(string $attemptId, int $sessionRevision): void;
    /** Whether a command of this type in the attempt was ever included in a snapshot built for its endpoint. */
    public function attemptDisclosed(string $attemptId, string $type): bool;
    public function hasPendingControl(string $sessionId): bool;
    /** @return array<string,mixed>|null */
    public function pendingControl(string $sessionId): ?array;
    public function rememberRequest(string $sessionId, string $requestId, string $digest): bool;
    /**
     * Pending commands leave the server only here, for the given incarnation, and are recorded as disclosed.
     *
     * @return array<string,mixed>
     */
    public function snapshot(ListeningSession $session, ?string $incarnationId): array;
    public function observe(string $incarnationId, string $state, float $position, ?float $volume = null): void;
    /** The endpoint was heard from. What it last reported stands. */
    public function renewPresence(string $incarnationId): void;
    /** Record the cursor an endpoint reports and renew its presence. What it last reported about playback stands. */
    public function reportCursor(string $incarnationId, float $position): void;
    public function observeVolume(string $incarnationId, float $volume): void;
    /** @return array<string,mixed> */
    public function localRecovery(string $owner, string $incarnationId, string $tabId, string $credential): array;
    /** @param array<string,mixed> $result */
    public function completeLocalRecovery(string $incarnationId, array $result): void;
    /**
     * End an incarnation's registration, once, without renewing its presence. It is recorded as stopped
     * only where its silence is proved, and at a cursor only where it reported one; otherwise what it
     * last reported stands. An incarnation already retired as stopped stays as it is.
     */
    public function retireIncarnation(string $incarnationId, bool $stopped, ?float $position = null): void;
    public function supersedeIncarnationCommands(string $incarnationId): void;
    /**
     * Give an incarnation's place to its successor: its unanswered commands are addressed to the
     * successor and its epoch, keeping the mark that they were shown, and an open transfer names the
     * successor in each role the earlier incarnation held. Answered commands stay where they are.
     */
    public function succeedIncarnation(string $earlierId, string $successorId, int $successorEpoch): void;
    /** Whether the source of a transfer attempt answered its quiesce, whichever incarnation of its page answered it. */
    public function sourceQuiesced(string $attemptId): bool;
}
