<?php

declare(strict_types=1);

namespace App\Transcode\Interface\Resource;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Interface\Resource\AbstractResource;
use App\Transcode\Application\DTO\DiscMenu\DiscMenuPresentation;
use App\Transcode\Application\DTO\DiscMenu\DiscMenuSessionView;
use App\Transcode\Application\DTO\DiscMenu\DiscMenuStatus;
use OpenApi\Spec as OA;

#[OA\Schema(
    type: 'object',
    properties: [
        'id' => new OA\Schema(description: 'Session identifier', type: 'string', format: 'uuid'),
        'status' => new OA\Schema(
            description: '`preparing` until a media worker shows the menu, `menu` while it takes input, then `content` once a title started, or `failed` or `closed`',
            type: 'string',
            enum: [
                DiscMenuStatus::Preparing->value,
                DiscMenuStatus::Menu->value,
                DiscMenuStatus::Content->value,
                DiscMenuStatus::Failed->value,
                DiscMenuStatus::Closed->value,
            ],
        ),
        'revision' => new OA\Schema(description: 'Advances with every published change of the session state', type: 'integer', minimum: 0),
        'presentations' => new OA\Schema(
            description: 'Authored videos since the last navigation, in playing order',
            type: 'array',
            items: new OA\Schema(
                type: 'object',
                properties: [
                    'sequence' => new OA\Schema(description: 'Number of the presentation video file', type: 'integer', minimum: 1),
                    'mode' => new OA\Schema(type: 'string', enum: DiscMenuPresentation::MODES),
                    'aspect' => new OA\Schema(description: 'Display aspect of the coded frame', type: 'string', enum: DiscMenuPresentation::ASPECTS),
                    'width' => new OA\Schema(description: 'Coded frame width in pixels', type: 'integer'),
                    'height' => new OA\Schema(description: 'Coded frame height in pixels', type: 'integer'),
                    'ready' => new OA\Schema(description: 'Whether the presentation video can be fetched', type: 'boolean'),
                ],
                required: ['sequence', 'mode', 'aspect', 'width', 'height', 'ready'],
            ),
        ),
        'overlay' => new OA\Schema(
            description: 'The composed subpicture and button highlight; its image is fetched by revision',
            type: 'object',
            nullable: true,
            properties: [
                'revision' => new OA\Schema(type: 'integer', minimum: 1),
                'presentation' => new OA\Schema(description: 'Sequence of the presentation it belongs to', type: 'integer'),
                'button' => new OA\Schema(description: 'The selected button', type: 'integer'),
                'buttons' => new OA\Schema(
                    description: 'Button rectangles in coded frame pixels; both corners are inclusive',
                    type: 'array',
                    items: new OA\Schema(
                        type: 'object',
                        properties: [
                            'number' => new OA\Schema(type: 'integer'),
                            'x1' => new OA\Schema(type: 'integer'),
                            'y1' => new OA\Schema(type: 'integer'),
                            'x2' => new OA\Schema(type: 'integer'),
                            'y2' => new OA\Schema(type: 'integer'),
                        ],
                        required: ['number', 'x1', 'y1', 'x2', 'y2'],
                    ),
                ),
            ],
            required: ['revision', 'presentation', 'button', 'buttons'],
        ),
        'title' => new OA\Schema(
            description: 'The title the authored navigation started, as the Video and chapter start that play it',
            type: 'object',
            nullable: true,
            properties: [
                'videoPublicId' => new OA\Schema(
                    type: 'string',
                    minLength: PublicId::LENGTH,
                    maxLength: PublicId::LENGTH,
                    pattern: PublicId::SCHEMA_PATTERN,
                ),
                'chapter' => new OA\Schema(type: 'integer', minimum: 1),
                'startSeconds' => new OA\Schema(type: 'number', minimum: 0),
                'audioLanguage' => new OA\Schema(type: 'string', nullable: true),
                'subtitleLanguage' => new OA\Schema(type: 'string', nullable: true),
            ],
            required: ['videoPublicId', 'chapter', 'startSeconds', 'audioLanguage', 'subtitleLanguage'],
        ),
        'error' => new OA\Schema(description: 'Why the session failed', type: 'string', nullable: true),
    ],
    required: ['id', 'status', 'revision', 'presentations', 'overlay', 'title', 'error'],
    component: 'DiscMenuSession',
)]
final class DiscMenuSessionResource extends AbstractResource
{
    public static function from(mixed $source): array
    {
        assert($source instanceof DiscMenuSessionView);
        $state = $source->state->toArray();

        return [
            'id' => $source->id->toString(),
            'status' => $source->status->value,
            'revision' => $source->revision,
            'presentations' => $state['presentations'],
            'overlay' => $state['overlay'],
            'title' => $state['title'],
            'error' => $state['error'],
        ];
    }
}
