<?php

declare(strict_types=1);

namespace App\Tests\Functional\Transcode;

use App\Auth\Domain\Model\User;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Tests\Functional\TestCase;
use App\Transcode\Application\DTO\DesiredTranscodeState;
use App\Transcode\Application\DTO\MediaWorkerIdentity;
use App\Transcode\Application\DTO\TranscodeExecutionClaim;
use App\Transcode\Application\Port\TranscodeExecutionOwnershipPort;
use App\Transcode\Application\Port\TranscodeStoragePortInterface;
use App\Transcode\Domain\ValueObject\AudioProfile;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * The stream signing answer and the session read name the preparation stage of the generation a
 * media worker runs, from the job record that worker writes under its ownership fence.
 */
final class PreparationStageResponseTest extends TestCase
{
    private Connection $connection;
    private TranscodeExecutionOwnershipPort $ownership;
    private User $user;
    private Uuid $video;
    private PublicId $film;
    private Uuid $job;
    private PublicId $jobPublicId;
    private PublicId $session;
    private string $request;

    protected function setUp(): void
    {
        parent::setUp();
        $this->connection = self::getContainer()->get(Connection::class);
        $this->ownership = self::getContainer()->get(TranscodeExecutionOwnershipPort::class);
        $this->user = $this->createAdminUser();
    }

    public function testTheStageFollowsTheJobRecordTheWorkerWritesForItsGeneration(): void
    {
        $claim = $this->acceptedExecution();

        $starting = $this->refresh();
        self::assertSame($claim->runtime->generation, $starting['generation']);
        self::assertFalse($starting['ready']);
        self::assertSame('starting', $starting['preparationStage']);

        // The worker spawns the generation and publishes its first segment, as one fenced write here.
        $directory = self::getContainer()->get(TranscodeStoragePortInterface::class)
            ->forGeneration($this->video, '720p', $claim->runtime->generation, $this->job)
            ->resolveJobDirectory($this->video, '720p');
        self::assertTrue($this->ownership->withOwnership($claim, function () use ($directory): void {
            $this->connection->executeStatement(
                'UPDATE transcode_jobs SET output_directory = :directory, completed_segments = 1, segment_map = CAST(:segments AS jsonb) WHERE id = :job',
                [
                    'directory' => $directory,
                    'segments' => json_encode(['0' => ['path' => $directory . '/track-0-seg-00001.m4s', 'size' => 1024, 'duration' => 6.0]], JSON_THROW_ON_ERROR),
                    'job' => $this->job->toString(),
                ],
            );
        }));

        // The same kernel and entity manager answered the first signing, as one server worker does.
        $producing = $this->refresh();
        self::assertFalse($producing['ready']);
        self::assertSame('producing', $producing['preparationStage']);

        $show = new CommandTester(new Application($this->client->getKernel())->find('app:transcode:session:show'));
        self::assertSame(Command::SUCCESS, $show->execute(['publicId' => $this->session->toString(), '--json' => true]));
        $session = json_decode($show->getDisplay(), true, 32, JSON_THROW_ON_ERROR);
        self::assertSame('producing', $session['playback']['preparationStage']);
        self::assertSame(Command::SUCCESS, $show->execute(['publicId' => $this->session->toString()]));
        self::assertMatchesRegularExpression('/Preparation stage\s+producing/', $show->getDisplay());
    }

    /** @return array<string, mixed> the signing answer */
    private function refresh(): array
    {
        $response = $this->authenticatedRequest('POST', '/api/stream/sign', $this->user, [
            'path' => '/api/transcode/' . $this->film->toString() . '/master.m3u8',
            'requestId' => $this->request,
            'refresh' => true,
            'jobIds' => [$this->jobPublicId->toString()],
        ]);

        return $this->assertJsonResponse($response, 200, 'preparationStage');
    }

    /** A started session whose execution a media worker has claimed and accepted. */
    private function acceptedExecution(): TranscodeExecutionClaim
    {
        $this->video = Uuid::generate();
        $this->film = new PublicId();
        $this->job = Uuid::generate();
        $this->jobPublicId = new PublicId();
        $this->session = new PublicId();
        $this->request = Uuid::generate()->toString();
        $session = Uuid::generate();
        $this->connection->executeStatement(
            'INSERT INTO videos (id, public_id, path, hash, width, height, created_at, updated_at)'
            . " VALUES (:id, :public, '/media/film.mkv', :hash, 1920, 1080, clock_timestamp(), clock_timestamp())",
            ['id' => $this->video->toString(), 'public' => $this->film->toString(), 'hash' => random_bytes(16) |> bin2hex(...)],
        );
        $this->connection->executeStatement(
            'INSERT INTO transcode_jobs (id, public_id, video_id, quality_tier_name, status, reference_count, output_directory, owner_user_id, request_id, created_at, updated_at)'
            . " VALUES (:job, :public, :video, '720p', 'in_progress', 1, '/fixture/preparation', :user, :request, clock_timestamp(), clock_timestamp())",
            ['job' => $this->job->toString(), 'public' => $this->jobPublicId->toString(), 'video' => $this->video->toString(), 'user' => $this->user->getId()->toString(), 'request' => $this->request],
        );
        $this->connection->executeStatement(
            'INSERT INTO transcode_sessions (id, public_id, user_id, job_id, video_id, state, created_at, updated_at)'
            . " VALUES (:session, :public, :user, :job, :video, 'active', clock_timestamp(), clock_timestamp())",
            ['session' => $session->toString(), 'public' => $this->session->toString(), 'user' => $this->user->getId()->toString(), 'job' => $this->job->toString(), 'video' => $this->video->toString()],
        );
        $this->connection->transactional(fn (): mixed => $this->ownership->admit($this->job, $session, $this->request, new DesiredTranscodeState(AudioProfile::streamingStereo())));
        $claim = $this->ownership->claim($this->job, new MediaWorkerIdentity('baander.app:test', str_repeat('b', 32), 'media', 1));
        self::assertNotNull($claim);
        self::assertTrue($this->ownership->observe($claim, 'accepted'));

        return $claim;
    }
}
