<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Worker;

use App\Shared\Application\DTO\DeploymentProfile;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/** Bounded shared-kernel monotonic heartbeats; not a containment receipt. */
#[Exclude]
final class WorkerPeerHandshake
{
    /** A peer heartbeat this old confirms nothing: no work is admitted on it, and the pair does not count as ready. */
    public const float STALE_AFTER_SECONDS = 6.0;
    /**
     * A peer heartbeat this old means the peer stopped. A peer that ends in order says so in its
     * last heartbeat, so this bound is for one that was killed, or whose host or disk stood still.
     * It is as long as control has for its renewal, because a pause that the lease survives must
     * not end the pair.
     */
    public const float LOST_AFTER_SECONDS = LeaseAuthority::CONTROL_RENEW_AHEAD_SECONDS;
    /** One sixth of the staleness bound: six fresh chances per window at one write per second. */
    public const float HEARTBEAT_INTERVAL_SECONDS = self::STALE_AFTER_SECONDS / 6;
    /**
     * How long a unit waits for its peer to come up and for its own first child. Control starts
     * first, and the operator makes about 35 Docker calls to verify and start execution, so on a
     * loaded host the peer's container follows tens of seconds later.
     */
    public const float STARTUP_SECONDS = 90.0;
    /** Both units read the host's monotonic clock; this covers only the gap between two reads. */
    public const float FUTURE_TOLERANCE_SECONDS = 0.25;

    private readonly string $directory;
    private bool $established = false;
    /**
     * The last state actually written, without its timestamp; null before the first heartbeat.
     * @var array<string, mixed>|null
     */
    private ?array $writtenState = null;
    private float $writtenAt = 0.0;

    /**
     * @param (\Closure(): float)|null $clock the host's monotonic clock, read again after a heartbeat is read
     */
    public function __construct(string $directory, private readonly string $namespace, private readonly string $bootId, private readonly string $unit, private readonly float $startedAt, private readonly DeploymentProfile $deploymentProfile, private readonly ?\Closure $clock = null)
    {
        DeploymentLease::validateIdentity($namespace, $bootId);
        if (!in_array($unit, ['control', 'execution'], true) || !str_starts_with($directory, '/')) {
            throw new \InvalidArgumentException('Worker peer requires a private absolute directory and unit identity.');
        }
        $this->directory = rtrim($directory, '/') . '/' . $bootId;
        if (!is_dir($this->directory) && !@mkdir($this->directory, 0700, true)) {
            clearstatcache(true, $this->directory);
            if (!is_dir($this->directory)) {
                throw new \RuntimeException('Worker peer directory could not be created.');
            }
        }
        if (is_link($this->directory)
            || realpath($this->directory) !== $this->directory
            || fileowner($this->directory) !== fileowner('/proc/self') || (fileperms($this->directory) & 0777) !== 0700) {
            throw new \RuntimeException('Worker peer directory is unavailable or not canonical.');
        }
    }

    public function socketPath(): string
    {
        return $this->directory . '/native.sock';
    }

    public function publish(int $epoch, bool $ready, bool $draining, float $now): void
    {
        $state = ['namespace' => $this->namespace, 'bootId' => $this->bootId, 'unit' => $this->unit,
            'deploymentProfile' => $this->deploymentProfile->toJson(), 'epoch' => $epoch, 'ready' => $ready, 'draining' => $draining];
        // The state's epoch, readiness and draining flags must reach the peer within one tick;
        // the timestamp is liveness and refreshes only on the heartbeat cadence.
        if ($state === $this->writtenState && $now - $this->writtenAt < self::HEARTBEAT_INTERVAL_SECONDS) {
            return;
        }
        $path = $this->directory . '/' . $this->unit . '.json';
        $temporary = tempnam($this->directory, '.heartbeat-');
        if ($temporary === false) {
            throw new \RuntimeException('Cannot allocate worker heartbeat.');
        }
        try {
            $written = json_encode([...$state, 'time' => $now], JSON_THROW_ON_ERROR);
            if (file_put_contents($temporary, $written) !== strlen($written) || !chmod($temporary, 0600) || !rename($temporary, $path)) {
                throw new \RuntimeException('Cannot publish worker heartbeat.');
            }
        } finally {
            if (is_file($temporary)) {
                unlink($temporary);
            }
        }
        $this->writtenState = $state;
        $this->writtenAt = $now;
    }

    /** Missing initial peer is permitted only inside the startup deadline. */
    public function ready(?int $epoch, float $now): bool
    {
        $peer = $this->unit === 'control' ? 'execution' : 'control';
        $path = $this->directory . '/' . $peer . '.json';
        clearstatcache(true, $path);
        if (!file_exists($path)) {
            return $this->waiting($now);
        }
        if (is_link($path) || !is_file($path) || fileowner($path) !== fileowner('/proc/self') || (fileperms($path) & 0077) !== 0 || ($raw = file_get_contents($path, false, null, 0, 2049)) === false || strlen($raw) > 2048) {
            throw new \RuntimeException('Invalid worker peer heartbeat.');
        }
        // The caller read its clock before this read; a stall in between, such as CPU contention or
        // a slow filesystem under load, makes a heartbeat the peer published meanwhile look as if it
        // came from the future. Both clocks are the host's monotonic clock, so the later reading bounds it.
        $now = $this->clock === null ? $now : max($now, ($this->clock)());
        $value = json_decode($raw, true, 8, JSON_THROW_ON_ERROR);
        if (!is_array($value) || count($value) !== 8 || ($value['namespace'] ?? null) !== $this->namespace
            || ($value['deploymentProfile'] ?? null) !== $this->deploymentProfile->toJson()
            || ($value['bootId'] ?? null) !== $this->bootId || ($value['unit'] ?? null) !== $peer
            || !is_int($value['epoch'] ?? null) || $value['epoch'] < 1 || ($epoch !== null && $value['epoch'] !== $epoch)
            || !is_bool($value['ready'] ?? null) || !is_bool($value['draining'] ?? null)
            || (!is_int($value['time'] ?? null) && !is_float($value['time'] ?? null)) || !is_finite((float) $value['time'])) {
            throw new \RuntimeException('Worker peer identity or authority lost.');
        }
        // Separate failure sites: the supervisor records only the source line of a drain cause.
        if ($value['time'] > $now + self::FUTURE_TOLERANCE_SECONDS || $now - $value['time'] >= self::LOST_AFTER_SECONDS) {
            throw new \RuntimeException('Worker peer heartbeat lost.');
        }
        if ($value['draining']) {
            throw new \RuntimeException('Worker peer is draining.');
        }
        if (!$value['ready']) {
            return $this->waiting($now);
        }
        if ($now - $value['time'] >= self::STALE_AFTER_SECONDS) {
            return false;
        }
        $this->established = true;
        return true;
    }

    private function waiting(float $now): bool
    {
        if ($this->established || $now >= $this->startedAt + self::STARTUP_SECONDS) {
            throw new \RuntimeException('Worker peer startup or continuity deadline exceeded.');
        }
        return false;
    }
}
