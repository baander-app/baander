<?php

declare(strict_types=1);

namespace App\Tests\Fixtures\Download;

use App\Download\Infrastructure\Doctrine\OfflineDownloadRepository;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Tests\Fixtures\Party\PartyCreationRace;
use App\Tests\Fixtures\Shared\BlockedLockWait;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManager;

/**
 * The two PostgreSQL sessions of a download lock test: the test's own, over the disposable schema of
 * DownloadDeletionRace, and a child process's, which runs one command of download-deletion.php.
 */
trait DownloadLockSessions
{
    private Connection $observer;
    private Connection $worker;
    private int $workerPid;
    private EntityManager $manager;
    private OfflineDownloadRepository $downloads;
    private string $schema;

    /** @var list<array{process: resource, output: resource, application: string}> */
    private array $children = [];

    protected function setUp(): void
    {
        if (!getenv('OUTBOX_TEST_DATABASE_URL')) {
            self::markTestSkipped('Set OUTBOX_TEST_DATABASE_URL to a disposable PostgreSQL database.');
        }

        $this->schema = 'download_deletion_' . (random_bytes(8) |> bin2hex(...));
        $this->observer = PartyCreationRace::connect('public');
        self::assertStringStartsWith('18.', (string) $this->observer->fetchOne('SHOW server_version'));
        DownloadDeletionRace::createSchema($this->observer, $this->schema);
        $this->worker = PartyCreationRace::connect($this->schema);
        $this->workerPid = (int) $this->worker->fetchOne('SELECT pg_backend_pid()');
        $this->manager = DownloadDeletionRace::entityManager($this->worker);
        $this->downloads = new OfflineDownloadRepository($this->manager);
    }

    protected function tearDown(): void
    {
        foreach ($this->children as $child) {
            if (is_resource($child['process']) && proc_get_status($child['process'])['running']) {
                proc_terminate($child['process'], 9);
            }
        }
        if (isset($this->worker)) {
            while ($this->worker->isTransactionActive()) {
                $this->worker->rollBack();
            }
            $this->worker->close();
        }
        if (isset($this->observer)) {
            $this->observer->executeStatement('DROP SCHEMA IF EXISTS ' . $this->schema . ' CASCADE');
            $this->observer->close();
        }
    }

    /**
     * A committed, enabled account with one device.
     *
     * @return array{id: Uuid, email: string, device: PublicId}
     */
    private function user(): array
    {
        $id = Uuid::v4();
        $email = bin2hex(random_bytes(8)) . '@baander.app';
        $this->worker->executeStatement(
            'INSERT INTO users (id, public_id, name, email, password, created_at, updated_at) VALUES (?, ?, ?, ?, ?, now(), now())',
            [$id->toString(), new PublicId()->toString(), 'Downloading member', $email, 'test-only'],
        );
        $device = new PublicId();
        $this->worker->executeStatement(
            'INSERT INTO devices (id, public_id, user_id, device_id, created_at) VALUES (?, ?, ?, ?, now())',
            [Uuid::v4()->toString(), $device->toString(), $id->toString(), Uuid::v4()->toString()],
        );

        return ['id' => $id, 'email' => $email, 'device' => $device];
    }

    /** @return array{process: resource, output: resource, application: string} */
    private function start(string $command, string ...$arguments): array
    {
        $child = DownloadDeletionRace::start($this->schema, $command, ...$arguments);
        $this->children[] = $child;

        return $child;
    }

    /**
     * @param array{process: resource, output: resource, application: string} $child
     *
     * @return array<string, mixed>
     */
    private function finish(array $child): array
    {
        $deadline = microtime(true) + BlockedLockWait::LONGEST_SECONDS;
        while (proc_get_status($child['process'])['running']) {
            if (microtime(true) > $deadline) {
                proc_terminate($child['process'], 9);
                self::fail('The child did not finish.');
            }
            usleep(1000);
        }
        rewind($child['output']);
        $result = (string) stream_get_contents($child['output']);
        self::assertSame(0, proc_close($child['process']), $result);

        $decoded = json_decode($result, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        return $decoded;
    }
}
