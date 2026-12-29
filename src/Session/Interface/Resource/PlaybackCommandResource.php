<?php

declare(strict_types=1);

namespace App\Session\Interface\Resource;

use App\Session\Domain\Model\Playback\PlaybackCommandType;
use App\Shared\Interface\Resource\AbstractResource;
use OpenApi\Spec as OA;

#[OA\Schema(
    type: 'object',
    properties: [
        'id' => new OA\Schema(description: 'Command identifier.', type: 'string'),
        'attemptId' => new OA\Schema(description: 'Transfer attempt identifier.', type: 'string'),
        'revision' => new OA\Schema(type: 'integer', minimum: 0),
        'incarnationId' => new OA\Schema(
            description: 'Incarnation identifier of the endpoint the command is for, issued by the server when that endpoint registered.',
            type: 'string',
        ),
        'epoch' => new OA\Schema(type: 'integer', minimum: 1),
        'type' => new OA\Schema(
            type: 'string',
            enum: PlaybackCommandType::VALUES,
        ),
        'payload' => new OA\Schema(
            type: 'object',
            properties: [
                'media' => new OA\Schema(ref: PlaybackMediaResource::class, nullable: true),
                'queue' => new OA\Schema(
                    type: 'array',
                    items: new OA\Schema(type: 'string'),
                ),
                'currentTrackIndex' => new OA\Schema(type: 'integer', minimum: 0),
                'position' => new OA\Schema(type: 'number', minimum: 0),
                'desiredState' => new OA\Schema(
                    type: 'string',
                    enum: ['playing', 'paused', 'stopped'],
                ),
                'persistSubtitlePreference' => new OA\Schema(type: 'boolean'),
                'subtitleRendererSupported' => new OA\Schema(type: 'boolean'),
                'sameFile' => new OA\Schema(type: 'boolean'),
                'sourceGeneration' => new OA\Schema(type: 'string', format: 'uuid'),
                'volume' => new OA\Schema(
                    type: 'number',
                    nullable: true,
                    minimum: 0,
                    maximum: 1,
                ),
                'rate' => new OA\Schema(
                    description: 'How fast the media plays; 1 where it is absent. A `rate` command asks for this rate.',
                    type: 'number',
                    minimum: 0.5,
                    maximum: 3,
                ),
            ],
            required: ['media', 'queue', 'currentTrackIndex', 'position', 'desiredState'],
        ),
        'expiresAt' => new OA\Schema(type: 'string', format: 'date-time'),
    ],
    required: ['id', 'attemptId', 'revision', 'incarnationId', 'epoch', 'type', 'payload', 'expiresAt'],
    component: 'PlaybackCommandResource',
)]
final class PlaybackCommandResource extends AbstractResource
{
    public static function from(mixed $source): array
    {
        assert(is_array($source));

        $payload = $source['payload'];

        return [
            'id' => $source['id'],
            'attemptId' => $source['attemptId'],
            'revision' => $source['revision'],
            'incarnationId' => $source['incarnationId'],
            'epoch' => $source['epoch'],
            'type' => $source['type'],
            'payload' => [
                'media' => $payload['media'] === null ? null : PlaybackMediaResource::from($payload['media']),
                'queue' => $payload['queue'],
                'currentTrackIndex' => $payload['currentTrackIndex'],
                'position' => $payload['position'],
                'desiredState' => $payload['desiredState'],
                ...(isset($payload['persistSubtitlePreference']) ? ['persistSubtitlePreference' => $payload['persistSubtitlePreference']] : []),
                ...(isset($payload['subtitleRendererSupported']) ? ['subtitleRendererSupported' => $payload['subtitleRendererSupported']] : []),
                ...(isset($payload['rate']) ? ['rate' => $payload['rate']] : []),
                ...(isset($payload['volume']) ? ['volume' => $payload['volume']] : []),
                ...(isset($payload['sameFile']) ? ['sameFile' => $payload['sameFile']] : []),
                ...(isset($payload['sourceGeneration']) ? ['sourceGeneration' => $payload['sourceGeneration']] : []),
            ],
            'expiresAt' => $source['expiresAt'],
        ];
    }
}
