<?php

declare(strict_types=1);

namespace App\Transcode\Application\Port;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Transcode\Application\DTO\MediaTrack;
use App\Transcode\Application\Exception\SubtitleAssetPending;
use App\Transcode\Domain\ValueObject\PreparationStage;

interface TranscodeStreamingPortInterface
{
    /**
     * The renditions the client already has attached are a hint: an attached sibling stays in the
     * signed set on a smaller published lead than one that still has to join. The hint is trusted
     * only for the allowed jobs and only while it names their current generation.
     *
     * The preparation stage, a {@see PreparationStage} value, belongs to the returned generation and
     * is null once the session is ready and for an execution that has ended.
     *
     * @param list<string> $allowedJobPublicIds
     * @param list<array{jobId: string, generation: int}> $attachedRenditions
     * @return array{jobId: string, generation: int, revision: int, ready: bool, position: float, status: string, startTime: ?float, duration: ?float, renditionSet: string, preparationStage: ?string}|null
     */
    public function getPlaybackState(Uuid $videoId, array $allowedJobPublicIds, array $attachedRenditions = []): ?array;

    /**
     * @param list<array{jobId: string, generation: int}> $renditions
     * @param array{base:string, token:string}|null $receiver
     */
    public function getMasterManifest(Uuid $videoId, array $renditions, int $expiresAt, ?array $receiver = null): string;

    /** @param array{base:string, token:string}|null $receiver */
    public function getMediaManifest(PublicId $jobPublicId, MediaTrack $track, int $generation, int $expiresAt, ?array $receiver = null): string;

    public function getSegment(PublicId $jobPublicId, MediaTrack $track, int $segmentIndex, int $generation): ?string;

    public function getInitSegment(PublicId $jobPublicId, MediaTrack $track, int $generation): ?string;

    public function getSegmentPath(PublicId $jobPublicId, MediaTrack $track, int $segmentIndex, int $generation): ?string;

    /**
     * Resolve the availability-table key for a published track segment.
     *
     * Returns [jobId, tierKey, path] so the HTTP layer can check
     * SegmentAvailabilityInterface::isReady() before falling back to
     * file-stat polling. Returns null when the job/segment is unknown.
     *
     * @return array{jobId: Uuid, tierKey: string, path: string}|null
     */
    public function resolveSegmentAvailability(PublicId $jobPublicId, MediaTrack $track, int $segmentIndex, int $generation): ?array;

    public function getInitSegmentPath(PublicId $jobPublicId, MediaTrack $track, int $generation): ?string;

    /**
     * @param list<array{jobId: string, generation: int}> $renditions
     * @param array{base:string, token:string}|null $receiver
     */
    public function getDashManifest(Uuid $videoId, array $renditions, int $expiresAt, ?array $receiver = null): string;

    /**
     * @param list<string> $allowedJobPublicIds
     * @return list<array{name: string, height: int, width: int, bitrate: int, codec: string}>
     */
    public function getQualityLadderForVideo(Uuid $videoId, array $allowedJobPublicIds): array;

    // --- Subtitle Delivery ---

    /** @param array{base:string, token:string}|null $receiver */
    public function getSubtitleManifest(PublicId $jobPublicId, string $language, int $generation, int $expiresAt, ?string $revision = null, ?array $receiver = null): string;

    public function getSubtitleSegment(PublicId $jobPublicId, string $language, string $segmentName, int $generation, ?string $revision = null): ?string;

    /** @throws SubtitleAssetPending */
    public function getSubtitleSegmentPath(PublicId $jobPublicId, string $language, string $segmentName, int $generation, ?string $revision = null): ?string;
}
