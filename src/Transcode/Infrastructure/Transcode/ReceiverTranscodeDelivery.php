<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\Transcode;

use App\Catalog\Application\Port\VideoPortInterface;
use App\Shared\Application\Exception\ConflictException;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Transcode\Application\DTO\TranscodeRenditionSet;
use App\Transcode\Application\Port\PlaybackPortInterface;
use App\Transcode\Application\Port\ReceiverTranscodeDeliveryInterface;
use App\Transcode\Application\Port\TranscodeStreamingPortInterface;

final readonly class ReceiverTranscodeDelivery implements ReceiverTranscodeDeliveryInterface
{
    public function __construct(
        private PlaybackPortInterface $playback,
        private TranscodeStreamingPortInterface $streaming,
        private VideoPortInterface $videos,
    ) {}

    public function start(PublicId $video, string $requestId, array $options = []): array
    {
        $videoId = $this->videos->findByPublicId($video)?->getId()
            ?? throw new ConflictException('Playback media is unavailable.');
        $requestId = Uuid::fromString($requestId)->toString();
        $sessions = $this->playback->start(
            $videoId,
            $requestId,
            isset($options['audioStreamIndex']) ? (int) $options['audioStreamIndex'] : null,
            isset($options['audioOffsetMs']) ? (int) $options['audioOffsetMs'] : 0,
            isset($options['qualityTier']) && is_string($options['qualityTier']) ? $options['qualityTier'] : null,
            isset($options['selectedSubtitleKey']) && is_string($options['selectedSubtitleKey']) ? $options['selectedSubtitleKey'] : null,
            isset($options['subtitleOffsetMs']) ? (int) $options['subtitleOffsetMs'] : 0,
            isset($options['selectedSubtitleRevision']) && is_string($options['selectedSubtitleRevision']) ? $options['selectedSubtitleRevision'] : null,
            null,
            isset($options['position']) ? (float) $options['position'] : 0.0,
            isset($options['status']) && is_string($options['status']) ? $options['status'] : 'running',
        );
        if ($sessions === []) {
            throw new ConflictException('Owned media execution is unavailable.');
        }
        $this->playback->touchSessions(array_values($sessions));
        $state = $this->streaming->getPlaybackState($videoId, array_keys($sessions));
        if ($state === null) {
            throw new ConflictException('Media execution is unavailable.');
        }
        $jobs = [];
        if ($state['renditionSet'] !== '') {
            foreach (TranscodeRenditionSet::parse($state['renditionSet']) as $pair) {
                $jobs[] = ['jobId' => $pair['jobId'], 'generation' => $pair['generation']];
            }
        }
        if ($jobs === []) {
            $jobs[] = ['jobId' => $state['jobId'], 'generation' => $state['generation']];
        }

        return [
            'requestId' => $requestId,
            'jobs' => $jobs,
            'renditionSet' => $state['renditionSet'],
        ];
    }
}
