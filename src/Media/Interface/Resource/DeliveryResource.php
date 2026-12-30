<?php

declare(strict_types=1);

namespace App\Media\Interface\Resource;

use App\Media\Application\DTO\DeliveryDecision;
use App\Shared\Interface\Resource\AbstractResource;
use OpenApi\Spec as OA;

#[OA\Schema(
    type: 'object',
    properties: [
        'selectedSubtitleKey' => new OA\Schema(type: 'string', nullable: true),
        'subtitleDelivery' => new OA\Schema(type: 'string', enum: ['off', 'independent', 'burn-in']),
        'kind' => new OA\Schema(
            description: 'A `spoken` file that the destination cannot decode is `encoded` while the server converts it. Its URL then plays from the beginning only; ask again until the answer is `cached`, whose URL plays from any place. It has no URL yet while two other conversions of the member are under way.',
            type: 'string',
            enum: ['original', 'cached', 'copy', 'encoded', 'incompatible'],
        ),
        'reason' => new OA\Schema(type: 'string', nullable: true),
        'sourceQualityAvailable' => new OA\Schema(
            description: 'Whether this destination, with the same audio and subtitle selection, can play the video at the `source` quality: the original file, a copy, or an encode at the source\'s own frame that this server runs. Null for a track, and where the decision ended before judging it, such as for an unavailable audio or subtitle selection.',
            type: 'boolean',
            nullable: true,
        ),
        'url' => new OA\Schema(type: 'string', nullable: true),
        'requestId' => new OA\Schema(
            description: 'The client-generated request identifier, echoed for correlation.',
            type: 'string',
            nullable: true,
        ),
        'jobId' => new OA\Schema(type: 'string', nullable: true),
        'sessionId' => new OA\Schema(type: 'string', nullable: true),
        'selection' => new OA\Schema(
            nullable: true,
            properties: [
                'container' => new OA\Schema(type: 'string'),
                'transport' => new OA\Schema(
                    type: 'string',
                    enum: ['file', 'hls', 'dash'],
                ),
                'videoStreamIndex' => new OA\Schema(type: 'integer', nullable: true),
                'audioStreamIndex' => new OA\Schema(type: 'integer', nullable: true),
            ],
        ),
    ],
    required: ['kind'],
)]
final class DeliveryResource extends AbstractResource
{
    /** @return array<string, mixed> */
    public static function from(mixed $source): array
    {
        if (!$source instanceof DeliveryDecision) {
            throw new \InvalidArgumentException('Expected a media delivery decision.');
        }
        return [
            'kind' => $source->kind->value,
            'selectedSubtitleKey' => $source->selectedSubtitleKey,
            'subtitleDelivery' => $source->subtitleDelivery,
            'reason' => $source->reason,
            'sourceQualityAvailable' => $source->sourceQualityAvailable,
            'url' => $source->url,
            'requestId' => $source->requestId,
            'jobId' => $source->jobId,
            'sessionId' => $source->sessionId,
            'selection' => $source->selection === null ? null : [
                'container' => $source->selection->container,
                'transport' => $source->selection->transport,
                'videoStreamIndex' => $source->selection->videoStreamIndex,
                'audioStreamIndex' => $source->selection->audioStreamIndex,
            ],
        ];
    }
}
