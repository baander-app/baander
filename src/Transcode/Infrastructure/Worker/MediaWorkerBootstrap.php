<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\Worker;

use App\Shared\Application\DTO\DeploymentProfile;
use App\Shared\Infrastructure\Worker\NativeExecutionClient;
use App\Shared\Infrastructure\Worker\NativeExecutionClientInterface;
use App\Transcode\Application\DTO\MediaWorkerIdentity;
use App\Transcode\Infrastructure\FFmpeg\Download\DownloadEncoderQualification;
use App\Transcode\Infrastructure\FFmpeg\HardwareCapabilitiesProber;
use App\Transcode\Infrastructure\FFmpeg\ProcessExecutor;
use App\Transcode\Infrastructure\FFmpeg\WorkerEncoderCapabilitiesSnapshotStore;
use Baander\Core\EnvironmentVariable;
use Closure;
use Symfony\Component\DependencyInjection\Attribute\Exclude;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpKernel\KernelInterface;

/**
 * The start-up every process that runs the media loop shares once its entry point has checked
 * its admission: the native execution peer's handshake, the deployment authority check, the
 * kernel boot over the inherited configuration and, with video slots, the live encoder snapshot.
 * The encoders qualified for downloads join the snapshot later, while the media loop runs, and its
 * download work waits for them. It also writes the process's lifecycle events, the only lines on
 * its standard output.
 */
#[Exclude]
final class MediaWorkerBootstrap
{
    private ?KernelInterface $kernel = null;
    private ?WorkerEncoderStartup $encoders = null;

    private function __construct(
        private readonly MediaWorkerIdentity $identity,
        private readonly DeploymentProfile $deploymentProfile,
        private readonly string $environment,
        private readonly bool $debug,
        private readonly string $controlDatabaseUrl,
    ) {
    }

    /** Null when the supervisor passed no usable kernel configuration: a private worker never reads Dotenv files. */
    public static function fromEnvironment(MediaWorkerIdentity $identity, DeploymentProfile $deploymentProfile): ?self
    {
        $environment = getenv(EnvironmentVariable::APP_ENV);
        $debug = getenv(EnvironmentVariable::APP_DEBUG);
        $controlDatabaseUrl = getenv(EnvironmentVariable::DATABASE_CONTROL_URL);
        if (!is_string($environment) || preg_match('/\A[A-Za-z0-9_-]{1,64}\z/D', $environment) !== 1
            || !in_array($debug, ['0', '1'], true) || !is_string($controlDatabaseUrl) || $controlDatabaseUrl === ''
        ) {
            return null;
        }

        return new self($identity, $deploymentProfile, $environment, $debug === '1', $controlDatabaseUrl);
    }

    /**
     * The kernel is built only after the native peer and the deployment authority answered.
     *
     * @param Closure(string, bool): KernelInterface $kernel builds the kernel for an environment and debug flag
     */
    public function boot(Closure $kernel): ContainerInterface
    {
        ProcessExecutor::requireNativeExecution();
        $native = NativeExecutionClient::fromEnvironment('media-control', $this->identity->launchGeneration);
        if (($native->handshake()['ready'] ?? null) !== true) {
            throw new \RuntimeException('Native execution peer is not ready.');
        }
        ProcessExecutor::configureNativeExecution($native);
        $authority = DoctrineMediaWorkerAuthority::fromDsn($this->controlDatabaseUrl);
        $authority->assertActive();
        $this->kernel = $kernel($this->environment, $this->debug);
        $this->kernel->boot();
        $container = $this->kernel->getContainer();
        $container->set(NativeExecutionClientInterface::class, $native);
        if ($this->deploymentProfile->videoEncoderSlots > 0) {
            $this->startEncoders($container, $authority, $native);
        }

        return $container;
    }

    /** A download encoder qualification still running is cancelled first: its command must not outlive the process. */
    public function shutdown(): void
    {
        try {
            $this->encoders?->cancel();
        } finally {
            $this->kernel?->shutdown();
        }
    }

    /** @param array<string, mixed> $frame */
    public function announce(array $frame): void
    {
        $identity = [
            'deploymentId' => $this->identity->namespace,
            'supervisorBootId' => $this->identity->bootId,
            'workerId' => $this->identity->workerId,
            'generation' => $this->identity->launchGeneration,
        ];
        fwrite(STDOUT, json_encode([...$frame, 'pid' => getmypid(), 'identity' => $identity], JSON_THROW_ON_ERROR) . "\n");
    }

    private function startEncoders(ContainerInterface $container, MediaWorkerAuthorityInterface $authority, NativeExecutionClientInterface $native): void
    {
        $this->encoders = WorkerEncoderStartup::begin(
            self::service($container, 'worker.media.hardware_prober', HardwareCapabilitiesProber::class),
            self::service($container, 'worker.media.download_encoder_qualification', DownloadEncoderQualification::class),
            self::service($container, 'worker.media.encoder_snapshot_store', WorkerEncoderCapabilitiesSnapshotStore::class),
            $authority,
            $this->identity->bootId . ':' . $this->identity->launchGeneration,
            $native,
        );
        self::service($container, 'worker.media.runner', MediaWorkerRunner::class)->awaitDownloadEncoders($this->encoders);
    }

    /**
     * @template T of object
     * @param class-string<T> $class
     * @return T
     */
    private static function service(ContainerInterface $container, string $id, string $class): object
    {
        $service = $container->get($id);

        return $service instanceof $class ? $service : throw new \RuntimeException(sprintf('Media service %s is not configured.', $id));
    }
}
