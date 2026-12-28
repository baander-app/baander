<?php

declare(strict_types=1);

namespace App\Tests\Functional\Scheduler;

use App\Auth\Domain\Model\User;
use App\Scheduler\Application\Port\SchedulerManualOccurrenceRecorderInterface;
use App\Scheduler\Infrastructure\Doctrine\DoctrineSchedulerManualOccurrenceRecorder;
use App\Shared\Domain\Model\Email;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Tests\Fixtures\QuickPassword;
use App\Tests\Functional\TestCase;
use App\Tests\Support\FinalSchemaBootstrap;
use App\Tests\Support\LockOrder\RecordedConnection;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Tools\DsnParser;
use Symfony\Component\HttpFoundation\Response;

/** Real admin firewall and durable requests, with committed scheduler data in an isolated schema. */
final class ManualTriggerTest extends TestCase
{
    private ?Connection $scheduler = null;
    private ?Connection $observer = null;
    private ?string $schema = null;
    /** @var array<string, string> */
    private array $publicJobs = [];

    protected function setUp(): void
    {
        $url = getenv('OUTBOX_TEST_DATABASE_URL');
        if (!is_string($url) || $url === '') {
            self::markTestSkipped('Set OUTBOX_TEST_DATABASE_URL to disposable PostgreSQL.');
        }
        parent::setUp();
        $this->client->setServerParameter('HTTP_HOST', 'baander.app');
        $this->client->setServerParameter('SERVER_NAME', 'baander.app');
        $this->scheduler = RecordedConnection::open((new DsnParser(['postgresql' => 'pdo_pgsql']))->parse($url));
        $this->schema = 'scheduler_trigger_test_' . bin2hex(random_bytes(8));
        $this->scheduler->executeStatement('CREATE SCHEMA ' . $this->schema);
        $this->scheduler->executeStatement('SET search_path TO ' . $this->schema . ', public');
        // Recorder failures close its connection; fixture observations retain their own schema session.
        $this->observer = DriverManager::getConnection((new DsnParser(['postgresql' => 'pdo_pgsql']))->parse($url));
        $this->observer->executeStatement('SET search_path TO ' . $this->schema . ', public');

        FinalSchemaBootstrap::bootstrap($this->scheduler);
        $this->scheduler->executeStatement('DELETE FROM scheduled_jobs');

        $recorder = new DoctrineSchedulerManualOccurrenceRecorder($this->scheduler);
        static::getContainer()->set(DoctrineSchedulerManualOccurrenceRecorder::class, $recorder);
        self::assertSame($recorder, static::getContainer()->get(SchedulerManualOccurrenceRecorderInterface::class));
    }

    protected function tearDown(): void
    {
        try {
            if ($this->observer !== null && $this->schema !== null) {
                $this->observer->executeStatement('DROP SCHEMA ' . $this->schema . ' CASCADE');
            }
        } finally {
            $this->scheduler?->close();
            $this->observer?->close();
            parent::tearDown();
        }
    }

    public function testAnonymousRequestIsRejectedBeforeRecording(): void
    {
        $job = $this->job();
        $this->assertJsonResponse($this->anonymousRequest('POST', $this->path($job)), 401);
        self::assertSame(0, $this->countOccurrences());
    }

    public function testOrdinaryUserCannotTriggerAJob(): void
    {
        $user = $this->createTestUser('scheduler-user-' . bin2hex(random_bytes(8)) . '@baander.app');
        $this->assertJsonResponse($this->trigger($this->job(), $user, Uuid::generate()->toString()), 403);
        self::assertSame(0, $this->countOccurrences());
    }

    public function testAdminRetryReturnsOneCommittedOccurrenceEvenAfterJobDeletion(): void
    {
        $admin = $this->admin();
        $job = $this->job();
        $requestId = Uuid::generate()->toString();
        $first = $this->trigger($job, $admin, $requestId);
        $receipt = $this->assertJsonResponse($first, 202);
        self::assertSame($requestId, $first->headers->get('Idempotency-Key'));
        self::assertSame($this->publicJobs[$job->toString()], $receipt['data']['jobId']);
        self::assertNotSame($requestId, $receipt['data']['occurrenceId']);
        self::assertSame(PublicId::LENGTH, strlen($receipt['data']['occurrenceId']));
        self::assertSame(1, $this->countOccurrences());
        self::assertSame('manual', $this->database()->fetchOne('SELECT origin FROM scheduler_occurrences WHERE id = :id', ['id' => $requestId]), 'An independent connection observes committed intent before the HTTP receipt.');

        $this->database()->executeStatement('DELETE FROM scheduled_jobs WHERE id = :id', ['id' => $job->toString()]);
        $retry = $this->trigger($job, $admin, $requestId);
        self::assertSame($receipt, $this->assertJsonResponse($retry, 202));
        self::assertSame($requestId, $retry->headers->get('Idempotency-Key'));
        self::assertSame(1, $this->countOccurrences());
    }

    public function testAdminMalformedKeyCannotRecordAnOccurrence(): void
    {
        $this->assertJsonResponse($this->trigger($this->job(), $this->admin(), 'invalid-request'), 400);
        self::assertSame(0, $this->countOccurrences());
    }

    public function testAdminCannotReuseAnotherJobsRequestIdentity(): void
    {
        $admin = $this->admin();
        $requestId = Uuid::generate()->toString();
        $this->assertJsonResponse($this->trigger($this->job(), $admin, $requestId), 202);
        $this->assertJsonResponse($this->trigger($this->job(), $admin, $requestId), 409);
        self::assertSame(1, $this->countOccurrences());
    }

    public function testAdminNewRequestForMissingJobReturnsNotFound(): void
    {
        $this->assertJsonResponse($this->trigger(Uuid::generate(), $this->admin(), Uuid::generate()->toString()), 404);
        self::assertSame(0, $this->countOccurrences());
    }

    private function database(): Connection
    {
        return $this->observer ?? throw new \LogicException('Scheduler observer is not initialized.');
    }

    private function countOccurrences(): int
    {
        return (int) $this->database()->fetchOne('SELECT count(*) FROM scheduler_occurrences');
    }

    private function job(): Uuid
    {
        $id = Uuid::generate();
        $this->database()->executeStatement(<<<'SQL'
            INSERT INTO scheduled_jobs (public_id, id, revision, name, expression, job_type, command, status, parameters, created_at, updated_at, run_count)
            VALUES (substr(md5(random()::text), 1, 21), :id, :revision, :name, '* * * * *', 'console', 'app:manual-trigger-fixture', 'paused', CAST(:parameters AS JSON), clock_timestamp(), clock_timestamp(), 0)
            SQL, ['id' => $id->toString(), 'revision' => Uuid::generate()->toString(), 'name' => 'Manual trigger ' . $id->toString(), 'parameters' => '{"address":"scheduler@baander.app"}']);
        $this->publicJobs[$id->toString()] = (string) $this->database()->fetchOne('SELECT public_id FROM scheduled_jobs WHERE id = ?', [$id->toString()]);
        return $id;
    }

    private function admin(): User
    {
        $user = User::createByOperator(new Email('scheduler-admin-' . bin2hex(random_bytes(8)) . '@baander.app'), QuickPassword::hash('password'), 'Scheduler administrator', ['ROLE_USER', 'ROLE_ADMIN']);
        $this->userRepository->save($user);
        return $user;
    }

    private function path(Uuid $job): string
    {
        return '/api/admin/scheduler/jobs/' . ($this->publicJobs[$job->toString()] ?? (new PublicId())->toString()) . '/trigger';
    }

    private function trigger(Uuid $job, User $user, string $requestId): Response
    {
        $this->client->request('POST', $this->path($job), server: [
            'HTTP_HOST' => 'baander.app',
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_BAANDER_TEST_USER_ID' => $user->getId()->toString(),
            'HTTP_IDEMPOTENCY_KEY' => $requestId,
        ]);
        return $this->client->getResponse();
    }
}
