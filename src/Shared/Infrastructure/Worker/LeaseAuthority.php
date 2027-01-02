<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Worker;

use InvalidArgumentException;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * Conservatively translates committed lease replies into local monotonic authority.
 *
 * Invariant: local authority ends before the database lease can. Each confirmation says how long
 * the lease had left on the database's clock: the TTL that a renewal set, or what an observation
 * read. Local authority ends that long after the *start* of the request, by the host's monotonic
 * clock, less the safety margin. The database read its clock after that start, so its lease ends
 * later. Nothing but another confirmation moves the end, whatever a request without an answer
 * may have done. Only a suspended host stops this clock and not the database's; even then nobody
 * else can take the lease, because that needs this boot's retirement and not just its expiry.
 *
 * Within it a check is repeated until one is answered. Control renews while 20 s of its lease
 * remain. Execution observes every 2 s and keeps its authority for what the lease had left, 20 s
 * and more while control renews in time, so a pause of every service on the host costs neither
 * unit its authority before the lease is really at risk.
 */
#[Exclude]
final class LeaseAuthority
{
    public const int CONTROL_TTL_SECONDS = 30;
    public const float CONTROL_RENEW_AHEAD_SECONDS = 20.0;
    public const float OBSERVATION_INTERVAL_SECONDS = 2.0;
    /**
     * A boot acquires its lease once, and an acquisition without an answer is never repeated. It
     * may take half of the lease's term, which leaves the other half for the first renewal.
     */
    public const float ACQUISITION_SECONDS = self::CONTROL_TTL_SECONDS / 2;
    /** The limit of the first try of a renewal or an observation. Each further one may take twice as long as the one before it. */
    public const float FIRST_ATTEMPT_SECONDS = 2.0;
    /** A refused connection answers at once; the gap keeps retries from starting helpers back to back. */
    public const float RETRY_GAP_SECONDS = 0.5;
    public const float SAFETY_MARGIN_SECONDS = 0.1;

    private ?DeploymentLease $grant = null;
    private ?float $deadline = null;
    private ?float $nextAt = null;
    private ?float $lastTime = null;
    private ?int $pendingSequence = null;
    private ?float $pendingSince = null;
    private ?float $confirmedAt = null;
    private int $unanswered = 0;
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
            self::CONTROL_TTL_SECONDS,
            self::CONTROL_TTL_SECONDS - self::SAFETY_MARGIN_SECONDS - self::OBSERVATION_INTERVAL_SECONDS,
            self::SAFETY_MARGIN_SECONDS,
            observer: true,
        );
    }

    /**
     * Reserve one asynchronous request. No database or process work runs here.
     *
     * @return array{action: 'acquire'|'renew'|'observe', sequence: int, namespace: string, bootId: string, epoch: ?int, ttlSeconds: int, timeoutSeconds: float}|null
     */
    public function request(float $now): ?array
    {
        $this->advance($now);
        if ($this->revoked || $this->pendingSequence !== null || ($this->nextAt !== null && $now < $this->nextAt)) {
            return null;
        }
        $longest = $now + $this->ttlSeconds - $this->safetyMarginSeconds;
        if (!is_finite($longest) || $longest <= $now) {
            $this->revoked = true;
            throw new InvalidArgumentException('Lease request deadline must be finite and later than its start.');
        }
        $this->pendingSequence = ++$this->sequence;
        $this->pendingSince = $now;
        $action = $this->observer ? 'observe' : ($this->grant === null ? 'acquire' : 'renew');

        return [
            'action' => $action,
            'sequence' => $this->pendingSequence,
            'namespace' => $this->namespace,
            'bootId' => $this->bootId,
            'epoch' => $this->grant?->epoch,
            'ttlSeconds' => $this->ttlSeconds,
            'timeoutSeconds' => $action === 'acquire' ? min(self::ACQUISITION_SECONDS, $this->ttlSeconds / 2) : $this->attemptSeconds(($this->deadline ?? $longest) - $now),
        ];
    }

    /**
     * A try that gets no answer costs a helper process and its connection, and on a slow host the
     * next one of the same length would get none either. So the tries grow, up to what is left.
     */
    private function attemptSeconds(float $left): float
    {
        return min(self::FIRST_ATTEMPT_SECONDS * 2 ** min($this->unanswered, 10), $left);
    }

    /**
     * A null reply includes transport failure; only the current request can supply a grant.
     *
     * @param float|null $remainingSeconds what the lease had left on the database's clock; null for the whole TTL, as after a renewal
     */
    public function accept(int $sequence, ?DeploymentLease $grant, float $now, ?float $remainingSeconds = null): bool
    {
        $this->advance($now);
        if ($this->revoked || $this->pendingSequence !== $sequence || $this->pendingSince === null) {
            return false;
        }
        $lasts = min($this->ttlSeconds, $remainingSeconds ?? $this->ttlSeconds) - $this->safetyMarginSeconds;
        if ($grant === null || $grant->namespace !== $this->namespace || $grant->bootId !== $this->bootId
            || ($this->grant !== null && $grant->epoch !== $this->grant->epoch)
            || !is_finite($lasts) || $now >= $this->pendingSince + $lasts
        ) {
            $this->revoked = true;
            $this->pendingSequence = null;
            $this->pendingSince = null;
            return false;
        }
        $this->grant = $grant;
        $this->confirmedAt = $this->pendingSince;
        $this->deadline = $this->pendingSince + $lasts;
        // A lease that is about to end is looked at again while half of it is left.
        $this->nextAt = $this->pendingSince + min($this->ttlSeconds - $this->safetyMarginSeconds - $this->renewAheadSeconds, $remainingSeconds === null ? INF : $lasts / 2);
        $this->unanswered = 0;
        $this->pendingSequence = null;
        $this->pendingSince = null;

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
        $this->pendingSince = null;
        if ($this->grant === null && !$this->observer) {
            $this->revoked = true;
            return false;
        }
        ++$this->unanswered;
        $this->nextAt = $now + self::RETRY_GAP_SECONDS;

        return true;
    }

    /**
     * Why authority ended or may end soon, for the log.
     *
     * @return array{confirmedSecondsAgo: ?float, unansweredChecks: int}
     */
    public function evidence(float $now): array
    {
        return [
            'confirmedSecondsAgo' => $this->confirmedAt === null ? null : round(max(0.0, $now - $this->confirmedAt), 1),
            'unansweredChecks' => $this->unanswered + ($this->pendingSequence === null ? 0 : 1),
        ];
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
            || ($this->pendingSince !== null && $now >= $this->pendingSince + $this->ttlSeconds - $this->safetyMarginSeconds)
        ) {
            $this->revoked = true;
        }
    }
}
