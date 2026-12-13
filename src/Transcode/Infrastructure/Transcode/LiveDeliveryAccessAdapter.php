<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\Transcode;

use App\Catalog\Application\Port\VideoPortInterface;
use App\Media\Application\Port\PlaybackMediaAccessInterface;
use App\Media\Application\Port\PlaybackMediaUnavailable;
use App\Shared\Application\Exception\ConflictException;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Transcode\Application\Port\LiveDeliveryAccessPort;
use App\Transcode\Application\Service\PartyTranscodeSlots;
use App\Transcode\Domain\Model\TranscodeJob;
use App\Transcode\Domain\Repository\TranscodeJobRepositoryInterface;

/**
 * Checks the job owner's current access the way completed delivery does: the owner's library
 * scope must still show the job's video, or, for a job started for a party, that party's playback
 * grant must still cover the owner and the item the job plays. The grant is read only for an owner
 * whose libraries refuse the video. Each owner and video pair is checked once.
 */
final readonly class LiveDeliveryAccessAdapter implements LiveDeliveryAccessPort
{
    private const string UNAVAILABLE = 'Playback media is unavailable.';

    public function __construct(
        private TranscodeJobRepositoryInterface $jobs,
        private VideoPortInterface $videos,
        private PlaybackMediaAccessInterface $access,
        private ?PartyTranscodeSlots $parties = null,
    ) {
    }

    #[\Override]
    public function assertOwnerMayStream(PublicId $jobId): void
    {
        $this->assertOwnersMayStream([$jobId]);
    }

    #[\Override]
    public function assertOwnersMayStream(array $jobIds): void
    {
        $grants = [];
        foreach ($jobIds as $jobId) {
            [$job, $owner] = $this->job($jobId);
            $grants[$owner->toString() . ' ' . $job->getVideoId()->toString()][] = [$job, $owner];
        }
        foreach ($grants as $jobs) {
            [[$job, $owner]] = $jobs;
            $video = $this->videos->findByUuid($job->getVideoId()) ?? throw new ConflictException(self::UNAVAILABLE);
            try {
                $this->access->assertVideoAccess($owner, $video->getPublicId());
            } catch (PlaybackMediaUnavailable $refused) {
                if (!array_all($jobs, fn (array $pair): bool => $this->parties?->jobGrant($pair[0]->getId(), $owner, $video->getId()) !== null)) {
                    throw $refused;
                }
            }
        }
    }

    /** @return array{TranscodeJob, Uuid} the job and its owner */
    private function job(PublicId $jobId): array
    {
        $job = $this->jobs->findByPublicId($jobId);
        $owner = $job?->getOwnerUserId();
        if ($job === null || $owner === null) {
            throw new ConflictException(self::UNAVAILABLE);
        }

        return [$job, $owner];
    }
}
