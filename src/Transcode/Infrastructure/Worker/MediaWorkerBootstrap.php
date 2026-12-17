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
 * kernel boot over the inherited configuration and, with video slots, the encoder snapshot with the
 * encoders qualified for downloads. It also writes the process's lifecycle events, the only lines on
 * its standard output.
 */
#[Exclude]
final class MediaWorkerBootstrap
{
    private ?KernelInterface $kernel = null;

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
            $this->publishEncoderSnapshot($container, $authority);
        }

        return $container;
    }

    public function shutdown(): void
    {
        $this->kernel?->shutdown();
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

    private function publishEncoderSnapshot(ContainerInterface $container, DoctrineMediaWorkerAuthority $authority): void
    {
        $prober = $container->get('worker.media.hardware_prober');
        if (!$prober instanceof HardwareCapabilitiesProber) {
            throw new \RuntimeException('Media hardware prober is not configured.');
        }
        $profile = $prober->probeForWorker();
        $downloads = $container->get('worker.media.download_encoder_qualification');
        if (!$downloads instanceof DownloadEncoderQualification) {
            throw new \RuntimeException('Media download encoder qualification is not configured.');
        }
        $downloadEncoders = $downloads->qualify();
        $authority->assertActive();
        $snapshots = $container->get('worker.media.encoder_snapshot_store');
        if (!$snapshots instanceof WorkerEncoderCapabilitiesSnapshotStore) {
            throw new \RuntimeException('Media encoder snapshot store is not configured.');
        }
        $snapshots->publish($profile, $prober->getBitrateMultiplier(), $this->identity->bootId . ':' . $this->identity->launchGeneration, $downloadEncoders);
    }
}
