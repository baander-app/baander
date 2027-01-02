<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Worker;

use InvalidArgumentException;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * Conservatively translates committed lease replies into local monotonic authority.
 *
 * Local authority ends at the start of the last confirmed request plus the TTL less the safety
 * margin. A renewal commits expires_at = commit time + TTL and an observation requires the lease
 * to outlive the observation by its TTL, so local authority never outlasts the database lease.
 * The renewal margins leave room for retries through a host stall of about 5 s: control
 * renews while 20 s of its lease remain, and execution observes while 6 s of its window remain.
 */
#[Exclude]
final class LeaseAuthority
{
    public const int CONTROL_TTL_SECONDS = 30;
    public const float CONTROL_RENEW_AHEAD_SECONDS = 20.0;
    /** Execution observations require the control lease to outlive them by this much. */
    public const int OBSERVER_TTL_SECONDS = 8;
    public const float OBSERVER_RENEW_AHEAD_SECONDS = 6.0;
    /** A refused connection answers at once; the gap keeps retries from starting helpers back to back. */
    public const float RETRY_GAP_SECONDS = 0.5;
    private const float SAFETY_MARGIN_SECONDS = 0.1;

    private ?DeploymentLease $grant = null;
    private ?float $deadline = null;
    private ?float $retryAt = null;
    private ?float $lastTime = null;
    private ?int $pendingSequence = null;
    private ?float $pendingDeadline = null;
    private int $sequence = 0;
    private bool $revoked = false;

    public function __construct(
        public readonly string $namespace,
        public readonly string $bootId,
        private readonly int $ttlSeconds,
        private readonly float $renewAheadSeconds,
        private readonly float $safetyMarginSeconds = 0.1,
        private readonly bool $observer = false,
    ) {
        DeploymentLease::validateIdentity($namespace, $bootId);
        if ($ttlSeconds < 1 || $ttlSeconds > 3600 || !is_finite($renewAheadSeconds)
            || !is_finite($safetyMarginSeconds) || $safetyMarginSeconds <= 0 || $safetyMarginSeconds >= $ttlSeconds
            || $renewAheadSeconds <= 0 || $renewAheadSeconds >= $ttlSeconds - $safetyMarginSeconds
        ) {
            throw new InvalidArgumentException('Lease authority requires a TTL of 1..3600 seconds and positive safety and renewal margins fitting within its TTL.');
        }
    }

    /** The control unit acquires and renews the deployment lease. */
    public static function control(string $namespace, string $bootId): self
    {
        return new self(
            $namespace,
            $bootId,
            self::CONTROL_TTL_SECONDS,
            self::CONTROL_RENEW_AHEAD_SECONDS,
            self::SAFETY_MARGIN_SECONDS,
        );
    }

    /** The execution unit observes the lease that control holds. */
    public static function observer(string $namespace, string $bootId): self
    {
        return new self(
            $namespace,
            $bootId,
            self::OBSERVER_TTL_SECONDS,
            self::OBSERVER_RENEW_AHEAD_SECONDS,
            self::SAFETY_MARGIN_SECONDS,
            observer: true,
        );
    }

    /**
     * Reserve one asynchronous request. No database or process work runs here.
     *
     * @return array{action: 'acquire'|'renew'|'observe', sequence: int, namespace: string, bootId: string, epoch: ?int, ttlSeconds: int}|null
     */
    public function request(float $now): ?array
    {
        $this->advance($now);
        if ($this->revoked || $this->pendingSequence !== null
            || ($this->deadline !== null && $now < $this->deadline - $this->renewAheadSeconds)
            || ($this->retryAt !== null && $now < $this->retryAt)
        ) {
            return null;
        }
        $deadline = $now + ($this->ttlSeconds - $this->safetyMarginSeconds);
        if (!is_finite($deadline) || $deadline <= $now) {
            $this->revoked = true;
            throw new InvalidArgumentException('Lease request deadline must be finite and later than its start.');
        }
        $this->pendingSequence = ++$this->sequence;
        $this->pendingDeadline = $deadline;

        return [
            'action' => $this->observer ? 'observe' : ($this->grant === null ? 'acquire' : 'renew'),
            'sequence' => $this->pendingSequence,
            'namespace' => $this->namespace,
            'bootId' => $this->bootId,
            'epoch' => $this->grant?->epoch,
            'ttlSeconds' => $this->ttlSeconds,
        ];
    }

    /** A null reply includes transport failure; only the current request can supply a grant. */
    public function accept(int $sequence, ?DeploymentLease $grant, float $now): bool
    {
        $this->advance($now);
        if ($this->revoked || $this->pendingSequence !== $sequence || $this->pendingDeadline === null) {
            return false;
        }
        if ($grant === null || $grant->namespace !== $this->namespace || $grant->bootId !== $this->bootId
            || ($this->grant !== null && $grant->epoch !== $this->grant->epoch)
        ) {
            $this->revoked = true;
            $this->pendingSequence = null;
            $this->pendingDeadline = null;
            return false;
        }
        $this->grant = $grant;
        $this->deadline = $this->pendingDeadline;
        $this->pendingSequence = null;
        $this->pendingDeadline = null;

        return true;
    }

    /**
     * The helper could not confirm an outcome for the current request. For an acquisition this
     * revokes: one that committed unacknowledged denies every later one by this boot. Any other
     * request is dropped and another may follow after the retry gap: the confirmed deadline still
     * bounds authority, a renewal that committed unacknowledged only extends the database lease,
     * and an observation changes nothing, so the first one of a boot repeats as well.
     */
    public function abandon(int $sequence, float $now): bool
    {
        $this->advance($now);
        if ($this->revoked || $this->pendingSequence !== $sequence) {
            return false;
        }
        $this->pendingSequence = null;
        $this->pendingDeadline = null;
        if ($this->grant === null && !$this->observer) {
            $this->revoked = true;
            return false;
        }
        $this->retryAt = $now + self::RETRY_GAP_SECONDS;

        return true;
    }

    public function hasAuthority(float $now): bool
    {
        $this->advance($now);

        return !$this->revoked && $this->grant !== null;
    }

    public function isRevoked(float $now): bool
    {
        $this->advance($now);

        return $this->revoked;
    }

    /** Invalid framing, an unconfirmed acquisition and explicit shutdown permanently close authority. */
    public function revoke(float $now): void
    {
        $this->advance($now);
        $this->revoked = true;
    }

    /** Returns a currently authoritative token, never a token after local authority has expired. */
    public function lease(float $now): ?DeploymentLease
    {
        $this->advance($now);

        return $this->revoked ? null : $this->grant;
    }

    private function advance(float $now): void
    {
        if (!is_finite($now) || $now < 0 || ($this->lastTime !== null && $now < $this->lastTime)) {
            $this->revoked = true;
            throw new InvalidArgumentException('Lease authority requires finite, nonnegative, non-decreasing monotonic time.');
        }
        $this->lastTime = $now;
        if (($this->deadline !== null && $now >= $this->deadline)
            || ($this->pendingDeadline !== null && $now >= $this->pendingDeadline)
        ) {
            $this->revoked = true;
        }
    }
}
