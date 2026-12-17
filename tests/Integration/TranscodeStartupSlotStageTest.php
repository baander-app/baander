<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Shared\Application\DTO\DeploymentProfile;
use App\Shared\Application\Port\SleeperInterface;
use App\Shared\Application\Port\SystemSettingsPortInterface;
use App\Shared\Application\Port\TransactionPortInterface;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Transcode\Application\DTO\DesiredTranscodeState;
use App\Transcode\Application\Exception\TranscodeStartupUnavailableException;
use App\Transcode\Application\Service\TranscodeSessionShare;
use App\Transcode\Application\Service\TranscodeStartupWait;
use App\Transcode\Domain\Model\TranscodeSession;
use App\Transcode\Domain\ValueObject\AudioProfile;
use App\Transcode\Domain\ValueObject\PreparationStage;
use App\Transcode\Infrastructure\Doctrine\TranscodeRuntimeState;
use App\Transcode\Infrastructure\Doctrine\TranscodeSessionShareStore;
use App\Transcode\Interface\EventListener\TranscodeStartupUnavailableListener;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * A start that no media worker accepted before its admission deadline names the slot wait in its
 * busy answer only while other executions occupy every video slot, counted on PostgreSQL after the
 * start's own admissions are refused.
 */
final class TranscodeStartupSlotStageTest extends TestCase
{
    use OwnershipPersistenceHarness;

    private const array TABLES = ['videos', 'transcode_jobs', 'transcode_sessions', 'transcode_runtime_state', 'transcode_control_receipts', 'disc_menu_sessions', 'media_slot_holders', 'worker_deployment_leases'];
    private const int VIDEO_SLOTS = 2;

    public function testAStartWhileAnotherMembersStreamsFillEverySlotAnswersTheSlotWaitAndNamesNoneOfThem(): void
    {
        $connection = $this->isolate();
        $runtime = new TranscodeRuntimeState($connection, self::transaction($connection));
        $other = Uuid::generate();
        $this->admit($connection, $runtime, $other, 'accepted');
        $this->admit($connection, $runtime, $other, 'ready');
        $start = $this->admit($connection, $runtime, Uuid::generate(), 'pending');

        $refusal = $this->refusal($connection, $runtime, $start);

        self::assertSame(PreparationStage::AwaitingVideoSlot, $refusal->preparationStage);
        // The whole body: no member, session or video of the slot holders reaches it.
        self::assertSame(
            ['error' => [
                'message' => 'Transcode startup is temporarily unavailable. Please retry.',
                'code' => 503,
                'details' => ['preparationStage' => 'awaiting_video_slot'],
            ]],
            $this->answer($refusal),
        );
    }

    public function testTheStartsOwnRefusedAdmissionFreesTheSlotItHeldWhileItWaited(): void
    {
        $connection = $this->isolate();
        $runtime = new TranscodeRuntimeState($connection, self::transaction($connection));
        $this->admit($connection, $runtime, Uuid::generate(), 'accepted');
        // Pending before its deadline, the start's own admission holds the last video slot.
        $start = $this->admit($connection, $runtime, Uuid::generate(), 'pending');

        $refusal = $this->refusal($connection, $runtime, $start);

        self::assertSame('refused', $connection->fetchOne('SELECT outcome FROM transcode_runtime_state WHERE job_id = ?', [$start->getJobId()->toString()]));
        self::assertNull($refusal->preparationStage, 'Once refused, the start left a slot free, so it did not wait for one.');
        self::assertSame(
            ['error' => ['message' => 'Transcode startup is temporarily unavailable. Please retry.', 'code' => 503]],
            $this->answer($refusal),
        );
    }

    /** Waits out the admission deadline of a start no media worker accepts. */
    private function refusal(Connection $connection, TranscodeRuntimeState $runtime, TranscodeSession $start): TranscodeStartupUnavailableException
    {
        $profile = new DeploymentProfile(videoEncoderSlots: self::VIDEO_SLOTS);
        $share = new TranscodeSessionShare(
            new TranscodeSessionShareStore($connection, $profile),
            $runtime,
            self::transaction($connection),
            $this->createStub(SystemSettingsPortInterface::class),
            $profile,
            new NativeClock(),
        );
        $wait = new TranscodeStartupWait($runtime, $this->createStub(SleeperInterface::class), $share);
        try {
            $wait->await([$start], $this->requestOf($connection, $start));
        } catch (TranscodeStartupUnavailableException $refusal) {
            return $refusal;
        }
        self::fail('No media worker accepted the start.');
    }

    /** @return array<string, mixed> the busy answer's body */
    private function answer(TranscodeStartupUnavailableException $refusal): array
    {
        $event = new ExceptionEvent(
            $this->createStub(HttpKernelInterface::class),
            Request::create('https://baander.app/api/stream/sign', 'POST'),
            HttpKernelInterface::MAIN_REQUEST,
            $refusal,
        );
        (new TranscodeStartupUnavailableListener())($event);
        $response = $event->getResponse();
        self::assertNotNull($response);
        self::assertSame(503, $response->getStatusCode());
        self::assertSame('2', $response->headers->get('Retry-After'));

        return json_decode($response->getContent() ?: '', true, 32, JSON_THROW_ON_ERROR);
    }

    /** A session of the user whose execution was admitted and is now in the given outcome. */
    private function admit(Connection $connection, TranscodeRuntimeState $runtime, Uuid $user, string $outcome): TranscodeSession
    {
        $video = Uuid::generate();
        $session = TranscodeSession::create($user, Uuid::generate(), $video, AudioProfile::streamingStereo());
        $request = Uuid::generate()->toString();
        $connection->executeStatement(
            'INSERT INTO videos (id, public_id, path, hash, width, height, created_at, updated_at)'
            . " VALUES (:id, :public, '/media/slots.mkv', :hash, 1280, 720, clock_timestamp(), clock_timestamp())",
            ['id' => $video->toString(), 'public' => new PublicId()->toString(), 'hash' => random_bytes(16) |> bin2hex(...)],
        );
        $connection->executeStatement(
            'INSERT INTO transcode_jobs (id, public_id, video_id, quality_tier_name, status, reference_count, output_directory, owner_user_id, request_id, created_at, updated_at)'
            . " VALUES (:job, :public, :video, '720p', 'in_progress', 1, '/fixture/slots', :user, :request, clock_timestamp(), clock_timestamp())",
            ['job' => $session->getJobId()->toString(), 'public' => new PublicId()->toString(), 'video' => $video->toString(), 'user' => $user->toString(), 'request' => $request],
        );
        $connection->executeStatement(
            'INSERT INTO transcode_sessions (id, public_id, user_id, job_id, video_id, state, created_at, updated_at)'
            . " VALUES (:session, :public, :user, :job, :video, 'active', clock_timestamp(), clock_timestamp())",
            ['session' => $session->getId()->toString(), 'public' => $session->getPublicId()->toString(), 'user' => $user->toString(), 'job' => $session->getJobId()->toString(), 'video' => $video->toString()],
        );
        $connection->transactional(static fn (): mixed => $runtime->admit($session->getJobId(), $session->getId(), $request, new DesiredTranscodeState(AudioProfile::streamingStereo())));
        $connection->executeStatement('UPDATE transcode_runtime_state SET outcome = ? WHERE job_id = ?', [$outcome, $session->getJobId()->toString()]);

        return $session;
    }

    private function requestOf(Connection $connection, TranscodeSession $session): string
    {
        return (string) $connection->fetchOne('SELECT request_id FROM transcode_runtime_state WHERE job_id = ?', [$session->getJobId()->toString()]);
    }

    /** Copies of the slot tables in a schema of their own, so executions outside the test do not count. */
    private function isolate(): Connection
    {
        $connection = $this->manager->getConnection();
        $schema = 'transcode_slots_' . (random_bytes(6) |> bin2hex(...));
        $connection->executeStatement('CREATE SCHEMA ' . $schema);
        foreach (self::TABLES as $table) {
            $connection->executeStatement(sprintf('CREATE TABLE %1$s.%2$s (LIKE public.%2$s INCLUDING ALL)', $schema, $table));
        }
        $connection->executeStatement(sprintf('SET LOCAL search_path TO %s, public', $schema));

        return $connection;
    }

    private static function transaction(Connection $connection): TransactionPortInterface
    {
        return new class ($connection) implements TransactionPortInterface {
            public function __construct(private readonly Connection $connection) {}

            public function run(callable $operation): mixed
            {
                return $this->connection->transactional(static fn (): mixed => $operation());
            }
        };
    }
}
