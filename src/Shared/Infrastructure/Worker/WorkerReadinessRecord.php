<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Worker;

use App\Shared\Application\DTO\DeploymentProfile;
use App\Shared\Application\DTO\DeploymentUnit;
use App\Shared\Application\DTO\WorkerAutoscalingProfile;
use Baander\Core\WorkerReadinessFile;
use Closure;
use InvalidArgumentException;
use RuntimeException;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * A worker unit's readiness as its supervisor last observed it, kept on the pair's IPC volume at
 * the place and within the bound WorkerReadinessFile sets. The supervisor replaces it atomically;
 * a reader accepts it only for the admitted identity, lease epoch, profiles and layout, and only
 * while it is fresh against a monotonic clock read after the read. Both sides read the same host
 * kernel's monotonic clock.
 */
#[Exclude]
final class WorkerReadinessRecord
{
    /** A record this old means its supervisor stopped observing. */
    public const float STALE_AFTER_SECONDS = WorkerPeerHandshake::STALE_AFTER_SECONDS;
    private const array FIELDS = ['namespace', 'bootId', 'unit', 'epoch', 'autoscalingProfile', 'deploymentProfile', 'workers', 'ready', 'cause', 'time'];

    private readonly string $path;

    public function __construct(string $ipcDirectory, private readonly string $namespace, private readonly string $bootId, private readonly string $unit,
        private readonly WorkerAutoscalingProfile $autoscaling, private readonly DeploymentProfile $deploymentProfile)
    {
        DeploymentLease::validateIdentity($namespace, $bootId);
        if (DeploymentUnit::tryFrom($unit) === null) {
            throw new InvalidArgumentException('Worker readiness requires an absolute IPC directory, a boot identity and a unit.');
        }
        $this->path = WorkerReadinessFile::path($ipcDirectory, $bootId, $unit);
        $directory = dirname($this->path);
        if (is_link($directory) || !is_dir($directory) || realpath($directory) !== $directory) {
            throw new InvalidArgumentException('Worker readiness requires the canonical boot directory on the IPC volume.');
        }
    }

    /**
     * @param array<string,int> $workers Worker ID to the generation the observation confirmed; empty unless ready.
     * @param array<string,string>|null $cause Why the unit is not ready, by reason and for a failure its class and source line; null when ready.
     */
    public function publish(int $epoch, array $workers, ?array $cause, float $now): void
    {
        if ($epoch < 1 || ($cause === null) === ($workers === [])) {
            throw new InvalidArgumentException('A ready record names its workers and no cause; a record that is not ready names a cause and no workers.');
        }
        $written = json_encode(['namespace' => $this->namespace, 'bootId' => $this->bootId, 'unit' => $this->unit, 'epoch' => $epoch,
            'autoscalingProfile' => $this->autoscaling->toJson(), 'deploymentProfile' => $this->deploymentProfile->toJson(),
            'workers' => (object) $workers, 'ready' => $cause === null, 'cause' => $cause, 'time' => $now], JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
        if (strlen($written) > WorkerReadinessFile::MAX_BYTES) {
            throw new RuntimeException('Worker readiness record exceeds its bound.');
        }
        // `docker container cp` takes the size from one stat and the bytes from a later open, so a
        // record that replaces one of another length in between would reach the reader cut off.
        $written = str_pad($written, WorkerReadinessFile::MAX_BYTES);
        $temporary = tempnam(dirname($this->path), '.readiness-');
        if ($temporary === false) {
            throw new RuntimeException('Cannot allocate worker readiness record.');
        }
        try {
            if (file_put_contents($temporary, $written) !== strlen($written) || !chmod($temporary, 0600) || !rename($temporary, $this->path)) {
                throw new RuntimeException('Cannot publish worker readiness record.');
            }
        } finally {
            if (is_file($temporary)) {
                unlink($temporary);
            }
        }
    }

    /**
     * The worker-to-generation map of a fresh ready record, or null while the record is valid
     * but not ready. A record of another identity, epoch, profile or layout, a stale one, one
     * dated ahead of the reader and a malformed one are rejected.
     *
     * @param Closure(): float $clock the host's monotonic clock, read after the record
     * @return array<string,int>|null
     */
    public static function accept(string $json, DeploymentLease $lease, string $unit, WorkerAutoscalingProfile $autoscaling, DeploymentProfile $deploymentProfile, Closure $clock): ?array
    {
        $now = $clock();
        if (strlen($json) > WorkerReadinessFile::MAX_BYTES) {
            throw new RuntimeException('Worker readiness record exceeds its bound.');
        }
        $value = json_decode($json, true, 4, JSON_THROW_ON_ERROR);
        // Separate failure sites: an unconfirmed readiness names only the source line.
        if (!is_array($value) || array_keys($value) !== self::FIELDS
            || $value['namespace'] !== $lease->namespace || $value['bootId'] !== $lease->bootId || $value['unit'] !== $unit) {
            throw new RuntimeException('Worker readiness record belongs to another unit.');
        }
        if ($value['epoch'] !== $lease->epoch) {
            throw new RuntimeException('Worker readiness record is from another lease epoch.');
        }
        if ($value['autoscalingProfile'] !== $autoscaling->toJson() || $value['deploymentProfile'] !== $deploymentProfile->toJson()) {
            throw new RuntimeException('Worker readiness record names other profiles.');
        }
        $time = $value['time'];
        if ((!is_int($time) && !is_float($time)) || !is_finite((float) $time) || !is_bool($value['ready']) || !is_array($value['workers'])) {
            throw new RuntimeException('Worker readiness record is malformed.');
        }
        if ($time > $now + WorkerPeerHandshake::FUTURE_TOLERANCE_SECONDS) {
            throw new RuntimeException('Worker readiness record is dated ahead of the reader.');
        }
        if ($now - $time >= self::STALE_AFTER_SECONDS) {
            throw new RuntimeException('Worker readiness record is stale.');
        }
        if (!$value['ready']) {
            if ($value['workers'] !== [] || !is_array($value['cause']) || !array_all($value['cause'], static fn (mixed $part): bool => is_string($part))) {
                throw new RuntimeException('Worker readiness record is malformed.');
            }
            return null;
        }
        $workers = $value['workers'];
        $expected = array_keys(WorkerReadinessObservation::layout($unit, $autoscaling, $deploymentProfile));
        $observed = array_keys($workers);
        sort($expected);
        sort($observed);
        if ($value['cause'] !== null || $observed !== $expected || !array_all($workers, static fn (mixed $generation): bool => is_int($generation) && $generation >= 1)) {
            throw new RuntimeException('Worker readiness record differs from the unit layout.');
        }
        /** @var array<string,int> $workers */
        return $workers;
    }
}
