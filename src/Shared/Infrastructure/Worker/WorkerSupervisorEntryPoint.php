<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Worker;

use App\Shared\Application\DTO\DeploymentProfile;
use App\Shared\Application\DTO\WorkerAutoscalingProfile;
use App\Shared\Application\DTO\WorkerRuntimeConfiguration;
use App\Shared\Application\Exception\DatabaseTimeZoneException;
use App\Shared\Application\Exception\WorkerTransportConfigurationException;
use App\Shared\Application\Port\WorkerSupervisorRunnerInterface;
use Baander\Core\EnvironmentVariable;
use Closure;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * Turns the arguments of bin/worker-supervisor.php into one unit's runtime configuration and
 * runs the supervisor without the kernel.
 */
#[Exclude]
final class WorkerSupervisorEntryPoint
{
    public const int FAILURE = 1;
    public const int INVALID = 2;

    /** Accepted options and their defaults; null marks an option without a default. */
    private const array OPTIONS = [
        'deployment' => null,
        'boot-id' => null,
        'unit' => null,
        'deployment-profile' => null,
        'autoscaling-profile' => null,
        'scheduled-console-mib' => '0',
        'lock-dir' => '/tmp/baander-worker-locks',
        'ipc-dir' => '/run/baander-worker',
    ];

    /**
     * @param list<string> $arguments The arguments after the script name, each `--name=value`.
     * @param Closure(): WorkerSupervisorRunnerInterface $runner Built only once the arguments are accepted.
     * @param resource $errors
     */
    public static function run(array $arguments, Closure $runner, mixed $errors): int
    {
        try {
            $options = self::options($arguments);
            $configuration = new WorkerRuntimeConfiguration(
                self::identity($options, 'deployment', EnvironmentVariable::BAANDER_WORKER_NAMESPACE),
                self::identity($options, 'boot-id', EnvironmentVariable::BAANDER_WORKER_BOOT_ID),
                self::identity($options, 'unit', EnvironmentVariable::BAANDER_WORKER_UNIT),
                $options['scheduled-console-mib'] === '0' ? 0 : self::bytes($options, 'scheduled-console-mib'),
                self::string($options, 'lock-dir'),
                self::string($options, 'ipc-dir'),
                self::deploymentProfile($options),
                self::string($options, 'autoscaling-profile') |> WorkerAutoscalingProfile::fromJson(...),
            );
        } catch (\InvalidArgumentException $error) {
            fwrite($errors, $error->getMessage() . "\n");
            return self::INVALID;
        }
        try {
            return $runner()->run($configuration);
        } catch (WorkerTransportConfigurationException $error) {
            fwrite($errors, $error->getMessage() . "\n");
            return self::INVALID;
        } catch (DatabaseTimeZoneException $error) {
            fwrite($errors, $error->getMessage() . "\n");
            return self::FAILURE;
        } catch (\Throwable) {
            // Environment, transport and database diagnostics can contain secrets.
            fwrite($errors, "Worker supervisor failed; the deployment must be reconciled before replacement.\n");
            return self::FAILURE;
        }
    }

    /**
     * @param list<string> $arguments
     * @return array<string, ?string>
     */
    private static function options(array $arguments): array
    {
        $given = [];
        foreach ($arguments as $argument) {
            if (preg_match('/\A--([a-z][a-z-]*)=(.*)\z/Ds', $argument, $match) !== 1
                || !array_key_exists($match[1], self::OPTIONS) || array_key_exists($match[1], $given)
            ) {
                throw new \InvalidArgumentException('Worker options are --name=value pairs, each given at most once: ' . implode(', ', array_keys(self::OPTIONS)) . '.');
            }
            $given[$match[1]] = $match[2];
        }
        return $given + self::OPTIONS;
    }

    /** @param array<string, ?string> $options */
    private static function deploymentProfile(array $options): DeploymentProfile
    {
        $profile = self::string($options, 'deployment-profile') |> DeploymentProfile::fromJson(...);
        if ($profile != DeploymentProfile::fromEnvironment()) {
            throw new \InvalidArgumentException('Worker profile must match the web deployment profile.');
        }
        return $profile;
    }

    /** @param array<string, ?string> $options */
    private static function identity(array $options, string $option, string $environment): string
    {
        $value = $options[$option];
        $configured = $_SERVER[$environment] ?? $_ENV[$environment] ?? getenv($environment);
        if (is_string($configured) && $configured !== '' && $value !== null && $value !== $configured) {
            throw new \InvalidArgumentException('Worker options must match the container deployment, boot and unit identity.');
        }
        $value ??= $configured;
        if (!is_string($value) || $value === '') {
            throw new \InvalidArgumentException('Worker deployment, boot and unit identity are required.');
        }
        return $value;
    }

    /** @param array<string, ?string> $options */
    private static function bytes(array $options, string $option): int
    {
        $value = self::string($options, $option);
        if (preg_match('/\A[1-9][0-9]{0,6}\z/D', $value) !== 1 || (int) $value > 1_048_576) {
            throw new \InvalidArgumentException('The scheduled console reservation requires a positive integer MiB value of at most 1048576.');
        }
        return (int) $value * 1024 * 1024;
    }

    /** @param array<string, ?string> $options */
    private static function string(array $options, string $option): string
    {
        $value = $options[$option];
        if ($value === null || $value === '') {
            throw new \InvalidArgumentException('Worker profiles and private directories are required.');
        }
        return $value;
    }
}
