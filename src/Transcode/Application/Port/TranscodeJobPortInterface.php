<?php

declare(strict_types=1);

namespace App\Transcode\Application\Port;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Transcode\Application\Exception\TranscodeCleanupIncompleteException;
use App\Transcode\Domain\Model\TranscodeJob;
use App\Transcode\Domain\ValueObject\QualityTier;
use App\Transcode\Domain\ValueObject\PresentationSelection;

interface TranscodeJobPortInterface
{
    /**
     * @param array<array-key, string> $audioTrackLanguages
     */
    public function getOrCreateJob(
        Uuid $videoId,
        QualityTier $qualityTier,
        string $outputDirectory,
        Uuid $ownerUserId,
        array $audioTrackLanguages = [],
        ?PresentationSelection $presentationSelection = null,
        ?string $requestId = null,
    ): TranscodeJob;

    public function getOrCreateCopyJob(
        Uuid $videoId,
        string $outputDirectory,
        Uuid $ownerUserId,
        PresentationSelection $presentationSelection,
        int $width,
        int $height,
        ?string $requestId = null,
    ): TranscodeJob;

    public function findByUuid(Uuid $uuid): ?TranscodeJob;

    public function findByPublicId(PublicId $publicId): ?TranscodeJob;

    /**
     * The request identity of each job, by job ID, in one read; an unknown job is absent.
     *
     * @param list<Uuid> $jobIds
     *
     * @return array<string, string>
     */
    public function requestIds(array $jobIds): array;

    /** @return TranscodeJob[] */
    public function findOrphanedJobs(): array;

    /** @return TranscodeJob[] */
    public function findInProgressJobs(): array;

    /** @return TranscodeJob[] */
    public function findActiveByOwnerAndVideo(Uuid $ownerUserId, Uuid $videoId): array;

    /** @return TranscodeJob[] */
    public function findActiveByVideo(Uuid $videoId): array;

    /**
     * Removes every orphaned job whose worker has let go, with its output.
     *
     * @return int The number of jobs removed
     *
     * @throws TranscodeCleanupIncompleteException When the run reached every job and could not remove some
     */
    public function cleanupOrphanedJobs(): int;

    public function save(TranscodeJob $job): void;
}
