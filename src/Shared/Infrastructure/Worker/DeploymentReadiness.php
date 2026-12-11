<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Worker;

use Closure;
use Doctrine\DBAL\Connection;
use RuntimeException;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * Trusted host observation; grants no lifecycle claims and never submits work. Each unit's
 * supervisor observes its own processes and Redis registrations and publishes the result as a
 * readiness record; this reads both records with `docker cp`, which starts no process in a unit.
 */
#[Exclude]
final readonly class DeploymentReadiness
{
    /** Where the unit recipe mounts the pair's IPC volume. */
    private const string IPC_DIRECTORY = '/run/baander-worker';
    /**
     * How long a record that reads not ready may take to turn ready: three observation cycles, so
     * a check made just after the pair settled sees the supervisors' next observations.
     */
    public const float SETTLE_SECONDS = 3 * WorkerReadinessReporter::INTERVAL_SECONDS;
    private const int SETTLE_POLL_MICROSECONDS = 500_000;

    /**
     * @param Closure(list<string>):string $execute
     * @param (Closure(): float)|null $clock the host's monotonic clock
     */
    public function __construct(private Connection $connection, private Closure $execute, private ?Closure $clock = null, private float $settleSeconds = self::SETTLE_SECONDS)
    {
    }

    public function verify(DeploymentOperatorManifest $manifest, DeploymentRuntimeEnvironment $environment): void
    {
        $inventory = new DoctrineDeploymentInventory($this->connection);
        $boot = $inventory->findBoot($manifest->namespace, $manifest->bootId);
        if ($boot === null || $boot->manifestHash !== $manifest->fingerprint($environment)
            || $boot->retirementRequested || $boot->retired || $boot->daemonId !== $manifest->daemonId) {
            throw new RuntimeException('Worker readiness requires the exact active deployment manifest.');
        }
        $epoch = $this->activeEpoch($manifest);
        $execute = function (array $arguments) use ($manifest): string {
            if (trim(($this->execute)(['info', '--format', '{{.ID}}'])) !== $manifest->daemonId) {
                throw new RuntimeException('Worker daemon identity changed.');
            }
            return ($this->execute)($arguments);
        };
        $containers = [];
        foreach ([$boot->control, $boot->execution] as $state) {
            $binding = $state->binding;
            $recipe = $manifest->recipe($state->unit, $environment);
            if ($binding === null || !$state->startClaimed || $state->cancelled || $state->recipeHash !== $recipe->fingerprint()) {
                throw new RuntimeException('Worker readiness requires both admitted started units.');
            }
            (new DockerWorkerContainment($execute, $recipe))->verifyAdmission($binding->containerId, $manifest->namespace, $manifest->bootId, $state->unit);
            $running = json_decode($execute(['container', 'inspect', '--format', '{"id":{{json .Id}},"image":{{json .Image}},"running":{{json .State.Running}},"restarting":{{json .State.Restarting}}}', $binding->containerId]), true, 8, JSON_THROW_ON_ERROR);
            if (!is_array($running) || ($running['id'] ?? null) !== $binding->containerId || ($running['image'] ?? null) !== $manifest->imageId
                || ($running['running'] ?? null) !== true || ($running['restarting'] ?? null) !== false) {
                throw new RuntimeException('Admitted worker container is unavailable.');
            }
            $containers[$state->unit->value] = $binding->containerId;
        }
        $this->confirmRecords($manifest, $epoch, $containers, $execute);
        if ($this->activeEpoch($manifest) !== $epoch) {
            throw new RuntimeException('Worker lease changed during readiness observation.');
        }
        $current = $inventory->findBoot($manifest->namespace, $manifest->bootId);
        if ($current === null || $current->retirementRequested || $current->retired) {
            throw new RuntimeException('Worker retirement began during readiness observation.');
        }
    }

    /**
     * Both units' readiness records are fresh, ready and match the admitted pair. A record that is
     * valid but not ready is read again until the settle window closes; any other record fails.
     *
     * @param array<string,string> $containers Unit to container ID.
     * @param Closure(list<string>):string $execute
     */
    private function confirmRecords(DeploymentOperatorManifest $manifest, int $epoch, array $containers, Closure $execute): void
    {
        $lease = new DeploymentLease($manifest->namespace, $manifest->bootId, $epoch);
        $clock = $this->clock ?? static fn (): float => hrtime(true) / 1e9;
        $deadline = $clock() + $this->settleSeconds;
        while (true) {
            foreach ($containers as $unit => $container) {
                $source = $container . ':' . WorkerReadinessRecord::path(self::IPC_DIRECTORY, $manifest->bootId, $unit);
                $record = WorkerReadinessRecord::fromArchive($execute(['container', 'cp', $source, '-']), $unit);
                if (WorkerReadinessRecord::accept($record, $lease, $unit, $manifest->autoscaling, $manifest->deploymentProfile, $clock) !== null) {
                    unset($containers[$unit]);
                }
            }
            if ($containers === []) {
                return;
            }
            if ($clock() >= $deadline) {
                throw new RuntimeException('Worker readiness record did not turn ready.');
            }
            usleep(self::SETTLE_POLL_MICROSECONDS);
        }
    }

    private function activeEpoch(DeploymentOperatorManifest $manifest): int
    {
        $epoch = $this->connection->fetchOne("SELECT epoch FROM worker_deployment_leases WHERE namespace = :namespace AND owner_boot_id = :boot AND state = 'active' AND expires_at > clock_timestamp()",
            ['namespace' => $manifest->namespace, 'boot' => $manifest->bootId]);
        if ($epoch === false || (int) $epoch < 1) {
            throw new RuntimeException('Worker lease is not active and unexpired.');
        }
        return (int) $epoch;
    }
}
