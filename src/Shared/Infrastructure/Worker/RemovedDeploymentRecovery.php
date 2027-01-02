<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Worker;

use Closure;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * Retires a boot whose containers left the Docker daemon before their removal was recorded, as a
 * prune of stopped containers does. RegisteredDeploymentRecovery never takes absence as proof;
 * here an operator states that the containers were removed, and every record has to agree: the
 * registered daemon knows none of the registered IDs and no container with the boot's labels, and
 * the boot's lease, which a living supervisor renews, has expired. Isolation was verified when
 * each ID was registered, and a container cannot change it afterwards.
 *
 * A creation whose operator ended before it registered a container is withdrawn. The retirement
 * request commits first and refuses every later registration and start, so a container that
 * Docker still creates for it never runs.
 *
 * It reads the registration only, not the recipes, so the operator of a newer release retires a
 * boot whose own operator image is gone too.
 */
#[Exclude]
final readonly class RemovedDeploymentRecovery
{
    /** @param Closure(list<string>): string $dockerExecutor Fixed trusted endpoint and bounded I/O. */
    public function __construct(
        private DoctrineDeploymentInventory $inventory,
        private DoctrineDeploymentRetirement $retirements,
        private DoctrineDeploymentLease $leases,
        private Closure $dockerExecutor,
    ) {
    }

    /** @phpstan-impure */
    public function recover(string $namespace, string $bootId): bool
    {
        $boot = $this->inventory->findBoot($namespace, $bootId);
        if ($boot === null || $boot->retired) {
            return $boot !== null;
        }
        $this->assertRemoved($boot);
        if ($this->leases->findUnexpired($namespace, $bootId) !== null) {
            throw new \RuntimeException('The boot renewed its lease within the last lease term; a supervisor may still run.');
        }
        if (!$this->retirements->requestRetirement($namespace, $bootId)) {
            return false;
        }
        // An operator can have claimed or registered a unit until the request committed.
        $boot = $this->inventory->findBoot($namespace, $bootId);
        if ($boot === null) {
            throw new \RuntimeException('Deployment reservation disappeared during recovery.');
        }
        $this->assertRemoved($boot);
        foreach (self::openUnits($boot) as $state) {
            $settled = $state->binding === null
                ? $this->retirements->withdrawCreation($namespace, $bootId, $state->unit)
                : $this->retirements->beginUnitRetirement($state->binding) && $this->retirements->completeUnitRetirement($state->binding);
            if (!$settled) {
                return false;
            }
        }

        return $this->retirements->completeBootRetirement($namespace, $bootId);
    }

    /** @return list<DeploymentUnitState> */
    private static function openUnits(DeploymentBoot $boot): array
    {
        return array_filter([$boot->execution, $boot->control], static fn (DeploymentUnitState $state): bool => !$state->cancelled && $state->retirement?->completed !== true)
            |> array_values(...);
    }

    private function assertRemoved(DeploymentBoot $boot): void
    {
        $this->assertAbsent($boot->daemonId, ['label=app.baander.worker.namespace=' . $boot->namespace, 'label=app.baander.worker.boot-id=' . $boot->bootId]);
        foreach (self::openUnits($boot) as $state) {
            if ($state->binding !== null) {
                $this->assertAbsent($state->binding->daemonId, ['id=' . $state->binding->containerId]);
            }
        }
    }

    /** @param list<string> $filters */
    private function assertAbsent(string $daemonId, array $filters): void
    {
        $daemon = ($this->dockerExecutor)(['info', '--format', '{{.ID}}']);
        if (strlen($daemon) > 256 || trim($daemon) !== $daemonId) {
            throw new \RuntimeException('Docker daemon differs from the registered deployment.');
        }
        $arguments = ['container', 'ls', '--all', '--no-trunc'];
        foreach ($filters as $filter) {
            array_push($arguments, '--filter', $filter);
        }
        if (trim(($this->dockerExecutor)([...$arguments, '--format', '{{.ID}}'])) !== '') {
            throw new \RuntimeException('A container of the boot still exists; ordinary recovery retires it.');
        }
    }
}
