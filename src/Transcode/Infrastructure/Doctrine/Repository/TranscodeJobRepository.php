<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\Doctrine\Repository;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Transcode\Domain\Model\TranscodeJob;
use App\Transcode\Domain\Model\TranscodeJobState;
use App\Transcode\Domain\Repository\TranscodeJobRepositoryInterface;
use App\Transcode\Domain\ValueObject\TranscodeStatus;
use App\Transcode\Domain\ValueObject\PresentationSelection;
use App\Transcode\Infrastructure\Doctrine\Entity\TranscodeJobEntity;
use App\Transcode\Infrastructure\Doctrine\Entity\TranscodeSessionEntity;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;

final class TranscodeJobRepository implements TranscodeJobRepositoryInterface
{
    /** Job IDs bound into one lookup statement. */
    private const int LOOKUP_BATCH = 1000;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    public function save(TranscodeJob $job): void
    {
        $entity = $this->findEntityOrCreate($job);
        $this->syncToEntity($job, $entity);
        $this->entityManager->persist($entity);
        $this->entityManager->flush();
    }

    public function persist(TranscodeJob $job): void
    {
        $entity = $this->findEntityOrCreate($job);
        $this->syncToEntity($job, $entity);
        $this->entityManager->persist($entity);
    }

    public function flush(): void
    {
        $this->entityManager->flush();
    }

    public function findByUuid(Uuid $uuid): ?TranscodeJob
    {
        $entity = $this->entityManager
            ->getRepository(TranscodeJobEntity::class)
            ->find($uuid);

        if ($entity !== null) {
            $this->entityManager->refresh($entity);
        }
        return $entity !== null ? $this->toDomain($entity) : null;
    }

    public function findByPublicId(PublicId $publicId): ?TranscodeJob
    {
        $entity = $this->entityManager
            ->createQueryBuilder()
            ->select('j')
            ->from(TranscodeJobEntity::class, 'j')
            ->where('j.publicId = :publicId')
            ->setParameter('publicId', $publicId)
            ->getQuery()
            ->setHint(Query::HINT_REFRESH, true)
            ->getOneOrNullResult();

        return $entity !== null ? $this->toDomain($entity) : null;
    }

    public function requestIds(array $jobIds): array
    {
        $requestIds = [];
        // Plain rows: a job's request identity never changes, and no entity joins the identity map.
        foreach (array_chunk($jobIds, self::LOOKUP_BATCH) as $batch) {
            $rows = $this->entityManager->createQuery('SELECT j.id, j.requestId FROM ' . TranscodeJobEntity::class . ' j WHERE j.id IN (:ids)')
                ->setParameter('ids', array_map(static fn (Uuid $id): string => $id->toString(), $batch))
                ->getArrayResult();
            foreach ($rows as $row) {
                $id = $row['id'] instanceof Uuid ? $row['id'] : Uuid::fromString((string) $row['id']);
                $requestIds[$id->toString()] = (string) $row['requestId'];
            }
        }

        return $requestIds;
    }

    public function findByOwnerVideoAndQuality(Uuid $ownerUserId, Uuid $videoId, string $qualityTierName, ?string $presentationKey = null, ?string $requestId = null): ?TranscodeJob
    {
        if ($requestId === null) {
            return null;
        }
        $entity = $this->entityManager
            ->getRepository(TranscodeJobEntity::class)
            ->findOneBy(['ownerUserId' => $ownerUserId, 'videoId' => $videoId, 'qualityTierName' => $qualityTierName, 'presentationKey' => $presentationKey ?? 'legacy', 'requestId' => $requestId]);

        if ($entity !== null) {
            $this->entityManager->refresh($entity);
        }
        return $entity !== null ? $this->toDomain($entity) : null;
    }

    /** @return TranscodeJob[] */
    public function findActiveByOwnerAndVideo(Uuid $ownerUserId, Uuid $videoId): array
    {
        $entities = $this->entityManager->createQueryBuilder()
            ->select('j')
            ->from(TranscodeJobEntity::class, 'j')
            ->where('j.ownerUserId = :owner')
            ->andWhere('j.videoId = :video')
            ->andWhere('j.status IN (:statuses)')
            ->setParameter('owner', $ownerUserId)
            ->setParameter('video', $videoId)
            ->setParameter('statuses', [TranscodeStatus::Pending->value, TranscodeStatus::InProgress->value, TranscodeStatus::Completed->value])
            ->getQuery()
            ->setHint(Query::HINT_REFRESH, true)
            ->getResult();
        return array_map(fn(TranscodeJobEntity $entity): TranscodeJob => $this->toDomain($entity), $entities);
    }

    public function findActiveByVideo(Uuid $videoId): array
    {
        // HINT_REFRESH forces re-hydration from the database even when the
        // entities are already managed — the encoding loop polls this method
        // waiting for a sibling job (in another process) to persist shared
        // values such as measured loudness, and the identity map would
        // otherwise keep returning stale in-memory state.
        $entities = $this->entityManager
            ->createQueryBuilder()
            ->select('j')
            ->from(TranscodeJobEntity::class, 'j')
            ->where('j.videoId = :videoId')
            ->andWhere('j.status IN (:statuses)')
            ->setParameter('videoId', $videoId)
            ->setParameter('statuses', [TranscodeStatus::Pending->value, TranscodeStatus::InProgress->value, TranscodeStatus::Completed->value])
            ->getQuery()
            ->setHint(Query::HINT_REFRESH, true)
            ->getResult();

        return array_map(fn(TranscodeJobEntity $e) => $this->toDomain($e), $entities);
    }

    /** @return TranscodeJob[] */
    public function findOrphanedJobs(): array
    {
        $entities = $this->entityManager
            ->getRepository(TranscodeJobEntity::class)
            ->findBy([
                'referenceCount' => 0,
                'status' => [TranscodeStatus::Pending->value, TranscodeStatus::InProgress->value],
            ]);

        return array_map(fn(TranscodeJobEntity $e) => $this->toDomain($e), $entities);
    }

    /** @return TranscodeJob[] */
    public function findInProgressJobs(): array
    {
        $entities = $this->entityManager
            ->getRepository(TranscodeJobEntity::class)
            ->findBy([
                'status' => [TranscodeStatus::Pending->value, TranscodeStatus::InProgress->value],
            ]);

        return array_map(fn(TranscodeJobEntity $e) => $this->toDomain($e), $entities);
    }

    public function delete(TranscodeJob $job): void
    {
        $entity = $this->entityManager
            ->getRepository(TranscodeJobEntity::class)
            ->find($job->getId());

        if ($entity === null) {
            return;
        }
        // The database deletes a job's sessions with the job. The unit of work has to let go of the
        // ones it manages: a session left pointing at the removed job would make the next flush
        // refuse that job as a new entity found through the session. It reads them from its own
        // identity map, not from a query, because another process may already have deleted a row
        // this unit of work still holds.
        $unitOfWork = $this->entityManager->getUnitOfWork();
        foreach ($unitOfWork->getIdentityMap()[TranscodeSessionEntity::class] ?? [] as $session) {
            if ($session instanceof TranscodeSessionEntity && !$unitOfWork->isUninitializedObject($session) && $session->getJob() === $entity) {
                $this->entityManager->detach($session);
            }
        }
        $this->entityManager->remove($entity);
        $this->entityManager->flush();
    }

    // --- Internal ---

    private function findEntityOrCreate(TranscodeJob $job): TranscodeJobEntity
    {
        $existing = $this->entityManager
            ->getRepository(TranscodeJobEntity::class)
            ->find($job->getId());

        if ($existing !== null) {
            return $existing;
        }

        return new TranscodeJobEntity(
            $job->getPublicId(),
            $job->getVideoId(),
            $job->getQualityTierName(),
            $job->getOwnerUserId(),
            $job->getStatus()->value,
            id: $job->getId(),
            requestId: $job->getRequestId(),
        );
    }

    private function toDomain(TranscodeJobEntity $entity): TranscodeJob
    {
        return TranscodeJob::reconstitute(new TranscodeJobState(
            id: $entity->getId(),
            publicId: $entity->getPublicId(),
            videoId: $entity->getVideoId(),
            qualityTierName: $entity->getQualityTierName(),
            status: TranscodeStatus::from($entity->getStatus()),
            referenceCount: $entity->getReferenceCount(),
            totalSegments: $entity->getTotalSegments(),
            completedSegments: $entity->getCompletedSegments(),
            outputDirectory: $entity->getOutputDirectory(),
            initSegmentPath: $entity->getInitSegmentPath(),
            segmentMap: $entity->getSegmentMap(),
            probeData: $entity->getProbeData(),
            videoCodec: $entity->getVideoCodec(),
            audioCodec: $entity->getAudioCodec(),
            videoBitrate: $entity->getVideoBitrate(),
            audioBitrate: $entity->getAudioBitrate(),
            width: $entity->getWidth(),
            height: $entity->getHeight(),
            framerate: $entity->getFramerate(),
            createdAt: $entity->getCreatedAt(),
            updatedAt: $entity->getUpdatedAt(),
            requestId: $entity->getRequestId(),
            failReason: $entity->getFailReason(),
            measuredLoudness: $entity->getMeasuredLoudness(),
            audioTrackLanguages: $entity->getAudioTrackLanguages(),
            audioSegmentMap: $entity->getAudioSegmentMap(),
            ownerUserId: $entity->getOwnerUserId(),
            presentationSelection: $entity->getPresentationSelection() === null ? null : PresentationSelection::fromArray($entity->getPresentationSelection()),
        ));
    }

    private function syncToEntity(TranscodeJob $job, TranscodeJobEntity $entity): void
    {
        $selection = $job->getPresentationSelection();
        $entity->setPresentationSelection($selection?->jsonSerialize(), $selection?->canonicalKey() ?? 'legacy');
        $entity->setStatus($job->getStatus()->value);
        $entity->setReferenceCount($job->getReferenceCount());
        $entity->setTotalSegments($job->getTotalSegments());
        $entity->setCompletedSegments($job->getCompletedSegments());
        $entity->setOutputDirectory($job->getOutputDirectory());
        $entity->setInitSegmentPath($job->getInitSegmentPath());
        $entity->setSegmentMap($job->getSegmentMap());
        $entity->setProbeData($job->getProbeData());
        $entity->setVideoCodec($job->getVideoCodec());
        $entity->setAudioCodec($job->getAudioCodec());
        $entity->setVideoBitrate($job->getVideoBitrate());
        $entity->setAudioBitrate($job->getAudioBitrate());
        $entity->setWidth($job->getWidth());
        $entity->setHeight($job->getHeight());
        $entity->setFramerate($job->getFramerate());
        $entity->setFailReason($job->getFailReason());
        $entity->setMeasuredLoudness($job->getMeasuredLoudness());
        $entity->setAudioTrackLanguages($job->getAudioTrackLanguages());
        $entity->setAudioSegmentMap($job->getAudioSegmentMap());
    }
}
