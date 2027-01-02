#!/usr/bin/env php
<?php

declare(strict_types=1);

use App\Shared\Application\DTO\DeploymentUnit;
use App\Shared\Infrastructure\Doctrine\DedicatedConnectionFactory;
use App\Shared\Infrastructure\Doctrine\Platform\ConnectionRefusal;
use App\Shared\Infrastructure\Worker\DeploymentJournalLimits;
use App\Shared\Infrastructure\Worker\DeploymentTimeBudget;
use App\Shared\Infrastructure\Worker\DeploymentOperatorCredentials;
use App\Shared\Infrastructure\Worker\DeploymentOperatorManifest;
use App\Shared\Infrastructure\Worker\DeploymentReadiness;
use App\Shared\Infrastructure\Worker\DockerDeploymentCreate;
use App\Shared\Infrastructure\Worker\DockerWorkerCommand;
use App\Shared\Infrastructure\Worker\DoctrineDeploymentInventory;
use App\Shared\Infrastructure\Worker\DoctrineDeploymentLease;
use App\Shared\Infrastructure\Worker\DoctrineDeploymentRetirement;
use App\Shared\Infrastructure\Worker\OutOfMemoryKillOrder;
use App\Shared\Infrastructure\Worker\RegisteredDeploymentRecovery;
use App\Shared\Infrastructure\Worker\RegisteredDeploymentStart;
use App\Shared\Infrastructure\Worker\RemovedDeploymentRecovery;
use Baander\Core\EnvironmentVariable;

// Trusted host-only composition root. Never boot Symfony, load dotenv, or mount
// Docker authority into an application container. Bound this process externally;
// interruption or an unconfirmed reply never permits repeating create/start.
ini_set('display_errors', '0');
ini_set('log_errors', '0');

$action = null;
$connection = null;
$configured = false;
$operationOwnsBoot = false;
$exitCode = 1;
$response = ['success' => false, 'action' => null, 'error' => 'operation_unconfirmed'];
try {
    $arguments = $_SERVER['argv'] ?? [];
    if (PHP_SAPI !== 'cli' || !is_array($arguments)) {
        throw new InvalidArgumentException('CLI invocation required.');
    }
    if (count($arguments) === 2 && $arguments[1] === '--help') {
        echo "Usage: php bin/worker-deployment.php <create|reconcile-create|start|status|readiness|recover|recover-removed> /absolute/manifest.json /absolute/credentials.json\n";
        echo "Use an external deadline. Unconfirmed create/start must be reconciled, never retried automatically.\n";
        exit(0);
    }
    if (count($arguments) !== 4 || !is_string($arguments[1])
        || !in_array($arguments[1], ['create', 'reconcile-create', 'start', 'status', 'readiness', 'recover', 'recover-removed'], true)
        || !is_string($arguments[2]) || !str_starts_with($arguments[2], '/') || !is_file($arguments[2])
        || !is_string($arguments[3])) {
        throw new InvalidArgumentException('Invalid operator invocation.');
    }
    $action = $arguments[1];
    require dirname(__DIR__) . '/vendor/autoload.php';
    $budget = new DeploymentTimeBudget(DeploymentTimeBudget::OPERATOR_SECONDS);
    $json = @file_get_contents($arguments[2], false, null, 0, 8193);
    if ($json === false) {
        throw new InvalidArgumentException('Cannot read manifest.');
    }
    $appHome = getenv(EnvironmentVariable::APP_HOME);
    if (!is_string($appHome) || $appHome === '') {
        throw new InvalidArgumentException('Operator image must declare APP_HOME.');
    }
    // A manifest that leaves the hardware encoder device's group unset takes it from this host.
    $manifest = DeploymentOperatorManifest::fromJson($json, $appHome,
        DeploymentOperatorManifest::hostDeviceGroup(...));
    $credentials = DeploymentOperatorCredentials::fromFile($arguments[3]);
    $recipes = [
        'control' => $manifest->recipe(DeploymentUnit::Control, $credentials->runtimeEnvironment),
        'execution' => $manifest->recipe(DeploymentUnit::Execution, $credentials->runtimeEnvironment),
    ];
    $manifestHash = $manifest->fingerprint($credentials->runtimeEnvironment);
    $connection = DedicatedConnectionFactory::fromParams($credentials->connectionParameters());
    $limits = DeploymentJournalLimits::operator($budget);
    $inventory = new DoctrineDeploymentInventory($connection, $limits);
    $retirements = new DoctrineDeploymentRetirement($connection, $limits);
    $leases = new DoctrineDeploymentLease($connection, $limits);
    $docker = new DockerWorkerCommand($manifest->dockerBinary, $manifest->dockerEndpoint, budget: $budget);
    $creator = new DockerDeploymentCreate($inventory, $docker->execute(...));
    $configured = true;
    $success = true;
    $result = [];
    $boot = $inventory->findBoot($manifest->namespace, $manifest->bootId);
    switch ($action) {
        case 'create':
            if ($boot !== null) {
                $success = false;
                $result = ['state' => 'creation_already_attempted'];
                break;
            }
            $host = json_decode($docker->execute(['info', '--format', '{"id":{{json .ID}},"cgroupVersion":{{json .CgroupVersion}},"securityOptions":{{json .SecurityOptions}}}']), true, 8, JSON_THROW_ON_ERROR);
            if (!is_array($host) || ($host['id'] ?? null) !== $manifest->daemonId || ($host['cgroupVersion'] ?? null) !== '2') {
                throw new RuntimeException('Docker host does not match the worker manifest or lacks cgroup v2.');
            }
            OutOfMemoryKillOrder::assertApplicable($host['securityOptions'] ?? null);
            if (!$inventory->reserveBoot($manifest->namespace, $manifest->bootId, $manifestHash, $manifest->deploymentProfile->fingerprint(), $manifest->daemonId,
                $recipes['control']->fingerprint(), $recipes['execution']->fingerprint())) {
                $success = false;
                $result = ['state' => 'reservation_denied'];
                break;
            }
            $operationOwnsBoot = true;
            foreach ($recipes as $recipe) {
                $creator->create($recipe);
            }
            $result = ['state' => 'created'];
            break;
        case 'reconcile-create':
            foreach ($recipes as $recipe) {
                $creator->reconcile($recipe);
            }
            $result = ['state' => 'created'];
            break;
        case 'start':
            if ($boot === null || $boot->manifestHash !== $manifestHash || $boot->retirementRequested
                || $boot->control->binding === null || $boot->execution->binding === null
                || $boot->control->startClaimed || $boot->execution->startClaimed) {
                $success = false;
                $result = ['state' => 'start_denied', 'readiness' => 'not_checked'];
                break;
            }
            $operationOwnsBoot = true;
            foreach ([$boot->control, $boot->execution] as $state) {
                $recipe = $recipes[$state->unit->value];
                $binding = $creator->reconcile($recipe);
                if ($binding != $state->binding) {
                    throw new RuntimeException('Immutable unit binding changed.');
                }
            }
            foreach ([$boot->control, $boot->execution] as $state) {
                $recipe = $recipes[$state->unit->value];
                if ($state->binding === null || !(new RegisteredDeploymentStart($inventory, $docker->execute(...), $recipe))->start($state->binding)) {
                    $success = false;
                    break;
                }
            }
            $result = ['state' => $success ? 'start_confirmed' : 'start_denied', 'readiness' => 'not_checked'];
            if (!$success) {
                $retirements->requestRetirement($manifest->namespace, $manifest->bootId);
            }
            break;
        case 'recover':
            $success = (new RegisteredDeploymentRecovery($inventory, $retirements, $docker->execute(...), $recipes))
                ->recover($manifest->namespace, $manifest->bootId);
            $result = ['state' => $success ? 'retired' : 'unconfirmed'];
            break;
        case 'recover-removed':
            $success = (new RemovedDeploymentRecovery($inventory, $retirements, $leases, $docker->execute(...)))
                ->recover($manifest->namespace, $manifest->bootId);
            $result = ['state' => $success ? 'retired' : 'unconfirmed'];
            break;
        case 'readiness':
            (new DeploymentReadiness($inventory, $leases, $docker->execute(...)))
                ->verify($manifest, $credentials->runtimeEnvironment);
            $result = ['state' => 'ready', 'readiness' => 'ready'];
            break;
        case 'status':
            $lease = $leases->findForContainment($manifest->namespace);
            $result = ['manifestMatches' => $boot?->manifestHash === $manifestHash,
                'retirement' => $boot === null ? 'unregistered' : ($boot->retired ? 'completed' : ($boot->retirementRequested ? 'pending' : 'none')),
                'reservation' => $lease === null ? 'none' : ($lease->bootId === $manifest->bootId ? 'this_boot' : 'another_boot'),
                'readiness' => 'not_checked', 'autoscaling' => ['state' => 'unavailable']];
            if ($boot?->manifestHash === $manifestHash && !$boot->retirementRequested && !$boot->retired
                && $boot->control->binding !== null && $lease?->bootId === $manifest->bootId) {
                try {
                    $status = json_decode($docker->execute(['exec', $boot->control->binding->containerId,
                        '/usr/local/bin/php', '-d', 'memory_limit=64M', $manifest->appHome . '/bin/worker-autoscaling-status.php',
                        $manifest->namespace, $manifest->bootId, (string) $lease->epoch, $manifest->autoscaling->toJson(),
                        $manifest->deploymentProfile->toJson()]), true, 8, JSON_THROW_ON_ERROR);
                    if (!is_array($status)) {
                        throw new RuntimeException('Invalid autoscaling status.');
                    }
                    $result['autoscaling'] = $status;
                } catch (Throwable) {
                    // Observation cannot alter deployment ownership or retirement.
                }
            }
            break;
    }
    $boot = $inventory->findBoot($manifest->namespace, $manifest->bootId);
    $units = [];
    foreach ([$boot?->control, $boot?->execution] as $state) {
        if ($state !== null) {
            $units[$state->unit->value] = ['containerId' => $state->binding?->containerId,
                'createClaimed' => $state->createClaimed, 'startClaimed' => $state->startClaimed,
                'cancelled' => $state->cancelled, 'removed' => $state->retirement?->completed === true];
        }
    }
    $response = ['success' => $success, 'action' => $action, 'result' => [
        'namespace' => $manifest->namespace, 'bootId' => $manifest->bootId, 'units' => $units,
        'deploymentProfile' => json_decode($manifest->deploymentProfile->toJson(), true, flags: JSON_THROW_ON_ERROR), ...$result,
    ]];
    $exitCode = $success ? 0 : 3;
} catch (Throwable $error) {
    if ($operationOwnsBoot && isset($connection, $manifest)) {
        try {
            $closing = DeploymentJournalLimits::operator(new DeploymentTimeBudget(DeploymentTimeBudget::CLOSING_SECONDS));
            (new DoctrineDeploymentRetirement($connection, $closing))->requestRetirement($manifest->namespace, $manifest->bootId);
        } catch (Throwable) {
            // Unknown journal outcomes remain reserved; recovery must reconcile.
        }
    }
    // Driver, JSON, Docker and filesystem diagnostics can contain credentials.
    $response = ['success' => false, 'action' => $action,
        'error' => $configured ? 'operation_unconfirmed' : 'invalid_configuration'];
    $exitCode = $configured ? 1 : 2;
    if ($configured) {
        // Class and source line only, never messages or traces.
        $causes = [];
        for ($cause = $error; $cause !== null && count($causes) < 4; $cause = $cause->getPrevious()) {
            $causes[] = ['error' => $cause::class, 'source' => basename($cause->getFile()) . ':' . $cause->getLine()];
        }
        $refusal = ConnectionRefusal::of($error);
        $diagnostic = json_encode(
            ['event' => 'worker_operator_unconfirmed', 'action' => $action, 'causes' => $causes]
                + ($refusal === null ? [] : ['databaseRefusal' => $refusal->value]),
            JSON_INVALID_UTF8_SUBSTITUTE,
        );
        if ($diagnostic !== false) {
            fwrite(STDERR, $diagnostic . "\n");
        }
    }
} finally {
    if ($connection !== null) {
        try {
            $connection->close();
        } catch (Throwable) {
        }
    }
}
echo json_encode($response, JSON_THROW_ON_ERROR), "\n";
exit($exitCode);
