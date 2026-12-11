<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transcode\Infrastructure\Transcode;

use App\Shared\Application\DTO\DeploymentProfile;
use App\Shared\Application\Port\SleeperInterface;
use App\Shared\Application\Port\SystemSettingsPortInterface;
use App\Shared\Application\Port\TransactionPortInterface;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Tests\Unit\Transcode\FreeTranscodeSessionShare;
use App\Transcode\Application\Command\CreateTranscodeSessionCommand;
use App\Transcode\Application\CommandHandler\CreateTranscodeSessionHandler;
use App\Transcode\Application\DTO\DesiredTranscodeState;
use App\Transcode\Application\DTO\TranscodeRuntimeSnapshot;
use App\Transcode\Application\Port\EncodePresentationPort;
use App\Transcode\Application\Port\TranscodeExecutionOwnershipPort;
use App\Transcode\Application\Port\TranscodeSessionPortInterface;
use App\Transcode\Application\Port\TranscodeStoragePortInterface;
use App\Transcode\Application\Service\MediaExecutionPolicy;
use App\Transcode\Application\Service\TranscodeStartupWait;
use App\Transcode\Domain\Model\TranscodeJob;
use App\Transcode\Domain\Model\TranscodeSession;
use App\Transcode\Domain\Repository\TranscodeJobRepositoryInterface;
use App\Transcode\Domain\ValueObject\AudioProfile;
use App\Transcode\Domain\ValueObject\PresentationSelection;
use App\Transcode\Domain\ValueObject\QualityTier;
use App\Transcode\Infrastructure\Storage\SegmentFileResolver;
use App\Transcode\Infrastructure\Storage\TranscodeFileStorage;
use App\Transcode\Infrastructure\Transcode\TranscodeJobService;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\EventDispatcher\EventDispatcher;

final class OwnedTranscodeJobTest extends TestCase
{
    use FreeTranscodeSessionShare;

    public function testTwoUsersAdmitIndependentJobsForTheSameVideoAndTier(): void
    {
        $repository = new OwnedJobRepository();
        $service = new TranscodeJobService($repository, new TranscodeFileStorage(new SegmentFileResolver('/cache')), new EventDispatcher(), $this->createStub(TranscodeExecutionOwnershipPort::class), $this->createStub(TransactionPortInterface::class), new NullLogger());
        $video = Uuid::generate();
        $alice = Uuid::generate();
        $bob = Uuid::generate();
        $first = $service->getOrCreateJob($video, QualityTier::p720(), '/cache', $alice, requestId: 'alice-request');
        $second = $service->getOrCreateJob($video, QualityTier::p720(), '/cache', $bob, requestId: 'bob-request');
        $again = $service->getOrCreateJob($video, QualityTier::p720(), '/cache', $alice, requestId: 'alice-request');
        self::assertFalse($first->getId()->equals($second->getId()));
        self::assertNotNull($first->getOwnerUserId());
        self::assertNotNull($second->getOwnerUserId());
        self::assertTrue($first->getOwnerUserId()->equals($alice));
        self::assertTrue($second->getOwnerUserId()->equals($bob));
        self::assertNotSame($first->getOutputDirectory(), $second->getOutputDirectory());
        self::assertStringEndsWith('/job-' . $first->getId()->toString(), $first->getOutputDirectory());
        self::assertSame($first, $again);
        self::assertCount(2, $repository->jobs);
        $first->attachSession();
        $first->markInProgress();
        $first->markCancelled();
        self::assertSame('pending', $second->getStatus()->value);
        self::assertSame(0, $second->getReferenceCount());
    }
    public function testLogicalRequestsKeepIndependentMutableJobs(): void
    {
        $repository = new OwnedJobRepository();
        $service = new TranscodeJobService($repository, new TranscodeFileStorage(new SegmentFileResolver('/cache')), new EventDispatcher(), $this->createStub(TranscodeExecutionOwnershipPort::class), $this->createStub(TransactionPortInterface::class), new NullLogger());
        $video = Uuid::generate();
        $owner = Uuid::generate();
        $selection = new PresentationSelection('copy', 'source-hash', 2, 4, 'mp4');
        $first = $service->getOrCreateCopyJob($video, '/cache', $owner, $selection, 1920, 1080, 'first-client-request');
        $again = $service->getOrCreateCopyJob($video, '/cache', $owner, $selection, 1920, 1080, 'first-client-request');
        $second = $service->getOrCreateCopyJob($video, '/cache', $owner, $selection, 1920, 1080, 'second-client-request');
        self::assertSame($first, $again);
        self::assertFalse($first->getId()->equals($second->getId()));
        self::assertSame($first->getPresentationSelection()?->canonicalKey(), $second->getPresentationSelection()?->canonicalKey());
        self::assertSame('first-client-request', $first->getRequestId());
        $fresh = $service->getOrCreateCopyJob($video, '/cache', $owner, $selection, 1920, 1080);
        $otherFresh = $service->getOrCreateCopyJob($video, '/cache', $owner, $selection, 1920, 1080);
        self::assertNotSame($fresh->getRequestId(), $otherFresh->getRequestId());
        self::assertFalse($fresh->getId()->equals($otherFresh->getId()));
    }

    public function testCopyReuseRequiresTheSameOwnerSourceAndSelectedStreams(): void
    {
        $repository = new OwnedJobRepository();
        $service = new TranscodeJobService($repository, new TranscodeFileStorage(new SegmentFileResolver('/cache')), new EventDispatcher(), $this->createStub(TranscodeExecutionOwnershipPort::class), $this->createStub(TransactionPortInterface::class), new NullLogger());
        $video = Uuid::generate();
        $owner = Uuid::generate();
        $selection = new PresentationSelection('copy', 'source-hash', 2, 4, 'mp4');
        $copy = $service->getOrCreateCopyJob($video, '/cache', $owner, $selection, 1920, 1080, 'copy-request');
        self::assertSame($copy, $service->getOrCreateCopyJob($video, '/cache', $owner, $selection, 1920, 1080, 'copy-request'));
        $otherAudio = $service->getOrCreateCopyJob($video, '/cache', $owner, new PresentationSelection('copy', 'source-hash', 2, 5, 'mp4'), 1920, 1080, 'copy-request');
        $otherSource = $service->getOrCreateCopyJob($video, '/cache', $owner, new PresentationSelection('copy', 'new-source', 2, 4, 'mp4'), 1920, 1080, 'copy-request');
        $otherOwner = $service->getOrCreateCopyJob($video, '/cache', Uuid::generate(), $selection, 1920, 1080, 'copy-request');
        $encoded = $service->getOrCreateJob($video, QualityTier::p720(), '/cache', $owner, [], new PresentationSelection('encode', 'source-hash', 2, 4, 'mp4', 'encoder-config'));
        self::assertCount(5, $repository->jobs);
        foreach ([$otherAudio, $otherSource, $otherOwner, $encoded] as $job) {
            self::assertFalse($copy->getId()->equals($job->getId()));
            self::assertNotSame($copy->getOutputDirectory(), $job->getOutputDirectory());
        }
    }

    public function testAdmissionReturnsEachUsersOwnedSessionAndReusesOnlyItsOwn(): void
    {
        $repository = new OwnedJobRepository();
        $storage = new TranscodeFileStorage(new SegmentFileResolver('/cache'));
        $jobs = new TranscodeJobService($repository, $storage, new EventDispatcher(), $this->createStub(TranscodeExecutionOwnershipPort::class), $this->createStub(TransactionPortInterface::class), new NullLogger());
        $rows = new OwnedAdmissionRows();
        $sessions = $this->createStub(TranscodeSessionPortInterface::class);
        $sessions->method('createSession')->willReturnCallback(static function (Uuid $user, Uuid $job, Uuid $video, AudioProfile $profile) use ($rows): TranscodeSession {
            $session = TranscodeSession::create($user, $job, $video, $profile);
            $rows->sessions[$session->getId()->toString()] = $session;
            return $session;
        });
        $sessions->method('findByUuid')->willReturnCallback(static function (Uuid $id) use ($rows): ?TranscodeSession { return $rows->sessions[$id->toString()] ?? null; });
        $ownership = $this->createStub(TranscodeExecutionOwnershipPort::class);
        $ownership->method('find')->willReturnCallback(static function (Uuid $job) use ($rows): ?TranscodeRuntimeSnapshot { return $rows->runtimes[$job->toString()] ?? null; });
        $ownership->method('admit')->willReturnCallback(static function (Uuid $job, Uuid $session, string $request, DesiredTranscodeState $desired) use ($rows): TranscodeRuntimeSnapshot {
            return $rows->runtimes[$job->toString()] = new TranscodeRuntimeSnapshot($job, $session, $request, $desired, 1, 1, 1, 'accepted', null, null, true);
        });
        $transaction = $this->createStub(TransactionPortInterface::class);
        $transaction->method('run')->willReturnCallback(static fn(callable $operation): mixed => $operation());
        $presentations = $this->createStub(EncodePresentationPort::class);
        $presentations->method('select')->willReturn(new PresentationSelection('encode', 'source-hash', 0, 1, 'mp4', 'encoder-config'));
        $share = $this->freeSessionShare();
        $handler = new CreateTranscodeSessionHandler(new MediaExecutionPolicy(new DeploymentProfile()), $jobs, $sessions, $storage, $ownership, $transaction, new TranscodeStartupWait($ownership, $this->createStub(SleeperInterface::class), $share), $presentations, $this->settings(), $share);
        $video = Uuid::generate();
        $alice = Uuid::generate();
        $bob = Uuid::generate();
        $first = $handler(new CreateTranscodeSessionCommand($alice, $video, QualityTier::p720(), AudioProfile::streamingStereo(), requestId: 'alice-request'));
        $second = $handler(new CreateTranscodeSessionCommand($bob, $video, QualityTier::p720(), AudioProfile::streamingStereo(), requestId: 'bob-request'));
        $again = $handler(new CreateTranscodeSessionCommand($alice, $video, QualityTier::p720(), AudioProfile::streamingStereo(), requestId: 'alice-request'));
        self::assertTrue($first->getUserId()->equals($alice));
        self::assertTrue($second->getUserId()->equals($bob));
        self::assertFalse($first->getJobId()->equals($second->getJobId()));
        self::assertSame($first, $again);
        self::assertCount(2, $rows->sessions);
        self::assertCount(2, $repository->jobs);
    }


    private function settings(): SystemSettingsPortInterface
    {
        $settings = $this->createStub(SystemSettingsPortInterface::class);
        $settings->method('get')->willReturn('bac');
        return $settings;
    }
}

final class OwnedJobRepository implements TranscodeJobRepositoryInterface
{
    /** @var array<string, TranscodeJob> */
    public array $jobs = [];
    public function save(TranscodeJob $job): void { $this->jobs[$job->getId()->toString()] = $job; }
    public function persist(TranscodeJob $job): void { $this->save($job); }
    public function flush(): void {}
    public function findByUuid(Uuid $uuid): ?TranscodeJob { return $this->jobs[$uuid->toString()] ?? null; }
    public function findByPublicId(PublicId $publicId): ?TranscodeJob { return null; }
    public function requestIds(array $jobIds): array
    {
        $requestIds = [];
        foreach ($jobIds as $id) {
            if (isset($this->jobs[$id->toString()])) {
                $requestIds[$id->toString()] = $this->jobs[$id->toString()]->getRequestId();
            }
        }
        return $requestIds;
    }
    public function findByOwnerVideoAndQuality(Uuid $ownerUserId, Uuid $videoId, string $qualityTierName, ?string $presentationKey = null, ?string $requestId = null): ?TranscodeJob
    {
        return array_find(
            $this->jobs,
            static fn(TranscodeJob $job): bool => $job->getOwnerUserId()?->equals($ownerUserId) && $job->getVideoId()->equals($videoId) && $job->getQualityTierName() === $qualityTierName && $job->getPresentationSelection()?->canonicalKey() === $presentationKey && $job->getRequestId() === $requestId,
        );
    }
    public function findActiveByOwnerAndVideo(Uuid $ownerUserId, Uuid $videoId): array { return []; }
    public function findActiveByVideo(Uuid $videoId): array { return []; }
    public function findOrphanedJobs(): array { return []; }
    public function findInProgressJobs(): array { return []; }
    public function delete(TranscodeJob $job): void { unset($this->jobs[$job->getId()->toString()]); }
}

final class OwnedAdmissionRows
{
    /** @var array<string, TranscodeSession> */
    public array $sessions = [];
    /** @var array<string, TranscodeRuntimeSnapshot> */
    public array $runtimes = [];
}
