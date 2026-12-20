<?php

declare(strict_types=1);

namespace App\Transcode\Application\Port;

use App\Shared\Domain\Model\PublicId;

/** Starts or reuses a transcode execution for a receiver grant and returns its storage descriptor. */
interface ReceiverTranscodeDeliveryInterface
{
    /**
     * @param array<string, mixed> $options Playback start options: audioStreamIndex, audioOffsetMs, qualityTier,
     *                                      selectedSubtitleKey, subtitleOffsetMs, selectedSubtitleRevision, position, status
     * @return array{requestId:string,jobs:list<array{jobId:string,generation:int}>,renditionSet:string}
     */
    public function start(PublicId $video, string $requestId, array $options = []): array;
}
