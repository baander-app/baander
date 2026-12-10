<?php

declare(strict_types=1);

namespace App\Tests\Integration\Transcode;

use App\Shared\Application\DTO\DeploymentProfile;
use App\Shared\Domain\Model\Uuid;
use App\Tests\Support\NativeExecutionFixture;
use App\Transcode\Application\DTO\DiscMenu\DiscMenuStatus;
use App\Transcode\Infrastructure\DiscMenu\DiscMenuSessionRun;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

/**
 * The media job's disc menu path against the migrated schema. The job runs as its own process
 * with a native execution peer and deployment authority, as the media worker launches it. Its
 * test kernel resolves disc titles through the in-memory lookup, which holds nothing in a fresh
 * process, so the job finds no disc. The runtime binary is absent from the CI image, so no case
 * here runs the real runtime.
 */
final class DiscMenuWorkerJobTest extends TestCase
{
    use DiscMenuSessionHarness {
        setUp as private prepareSchema;
        tearDown as private dropSchema;
    }

    private const string NAMESPACE = 'disc-menu.baander.app';
    private const string BOOT = 'd15c0e5ed15c0e5ed15c0e5ed15c0e5e';
    private const float JOB_SECONDS = 120.0;

    private string $root;
    private ?NativeExecutionFixture $native = null;

    protected function setUp(): void
    {
        $this->prepareSchema();
        $this->root = sys_get_temp_dir() . '/baander-disc-menu-job-' . bin2hex(random_bytes(8));
        mkdir($this->root, 0700);
    }

    protected function tearDown(): void
    {
        try {
            $this->native?->close();
        } finally {
            if (isset($this->root)) {
                new Filesystem()->remove($this->root);
            }
            $this->dropSchema();
        }
    }

    public function testTheJobFailsASessionWhoseDiscIsNotAvailableAndReleasesItsClaim(): void
    {
        [$session, $owner, $client] = $this->openSession();

        [$exit, $diagnostics, $errors] = $this->runJob($session);

        self::assertSame(0, $exit, $errors . $diagnostics);
        self::assertSame('', $diagnostics);
        $view = $this->store->read($session, $owner, $client);
        self::assertSame(DiscMenuStatus::Failed, $view?->status);
        self::assertSame('This disc is not available.', $view->state->error);
        self::assertSame(1, $view->revision);
        self::assertNull($this->row($session)['claim_token']);
        self::assertNull($this->row($session)['lease_expires_at']);
    }

    public function testTheJobLeavesASessionThatAnotherWorkerHolds(): void
    {
        [$session] = $this->openSession();
        self::assertNotNull($this->store->claim($session, 'another-worker', DiscMenuSessionRun::LEASE_SECONDS));
        $held = $this->row($session);

        [$exit, $diagnostics, $errors] = $this->runJob($session);

        self::assertSame(0, $exit, $errors . $diagnostics);
        self::assertSame($held, $this->row($session));
    }

    /**
     * Runs bin/worker-media-job.php for the session on the first video slot.
     *
     * @return array{int, string, string} exit code, diagnostic descriptor output and standard error
     */
    private function runJob(Uuid $session): array
    {
        $profile = new DeploymentProfile(videoEncoderSlots: 1, audioEncoderSlots: 1);
        $this->writer->executeStatement(
            "INSERT INTO worker_deployment_boots (namespace, boot_id, daemon_id, manifest_hash) VALUES (?, ?, 'disc-menu.baander.app', ?)",
            [self::NAMESPACE, self::BOOT, str_repeat('f', 64)],
        );
        $this->writer->executeStatement(
            "INSERT INTO worker_deployment_leases (namespace, owner_boot_id, epoch, state, expires_at) VALUES (?, ?, 1, 'active', clock_timestamp() + interval '1 hour')",
            [self::NAMESPACE, self::BOOT],
        );
        $this->native = new NativeExecutionFixture(self::NAMESPACE, self::BOOT, 1, $profile);
        $environment = [
            ...array_filter($_ENV, is_string(...)),
            ...getenv(),
            'APP_ENV' => 'test',
            'APP_DEBUG' => '0',
            'BAANDER_DEPLOYMENT_PROFILE' => $profile->toJson(),
            'BAANDER_WORKER_NAMESPACE' => self::NAMESPACE,
            'BAANDER_WORKER_BOOT_ID' => self::BOOT,
            'BAANDER_WORKER_ID' => 'media',
            'BAANDER_WORKER_ROLES' => 'media',
            'BAANDER_WORKER_GENERATION' => '1',
            'BAANDER_WORKER_LEASE_EPOCH' => '1',
            'BAANDER_NATIVE_SOCKET' => $this->native->socketPath(),
            'BAANDER_NATIVE_CLIENT_ID' => 'media-video-0',
            'BAANDER_NATIVE_CLIENT_GENERATION' => '1',
            'DATABASE_CONTROL_URL' => (string) getenv('OUTBOX_TEST_DATABASE_URL'),
            // libpq applies these options to every connection of the job, its kernel's and its authority's.
            'PGOPTIONS' => '-c search_path=' . $this->schema . ',public',
        ];
        $process = proc_open(
            [PHP_BINARY, dirname(__DIR__, 3) . '/bin/worker-media-job.php', 'disc-menu', $session->toString()],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['pipe', 'w'], 3 => ['pipe', 'w']],
            $pipes,
            null,
            $environment,
        );
        self::assertIsResource($process);
        [$errors, $diagnostics] = ['', ''];
        stream_set_blocking($pipes[2], false);
        stream_set_blocking($pipes[3], false);
        $deadline = hrtime(true) + (int) (self::JOB_SECONDS * 1e9);
        while (proc_get_status($process)['running'] && hrtime(true) < $deadline) {
            $errors .= (string) stream_get_contents($pipes[2]);
            $diagnostics .= (string) stream_get_contents($pipes[3]);
            usleep(20_000);
        }
        if (proc_get_status($process)['running']) {
            proc_terminate($process, SIGKILL);
        }
        $errors .= (string) stream_get_contents($pipes[2]);
        $diagnostics .= (string) stream_get_contents($pipes[3]);
        fclose($pipes[2]);
        fclose($pipes[3]);

        return [proc_close($process), $diagnostics, $errors];
    }
}
