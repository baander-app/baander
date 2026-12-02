<?php

declare(strict_types=1);

namespace App\Transcode\Interface\Resource;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Interface\Resource\AbstractResource;
use App\Transcode\Application\DTO\DiscMenu\DiscMenuControl;
use App\Transcode\Application\DTO\DiscMenu\DiscMenuPresentation;
use App\Transcode\Application\DTO\DiscMenu\DiscMenuSessionView;
use App\Transcode\Application\DTO\DiscMenu\DiscMenuStatus;
use OpenApi\Spec as OA;

#[OA\Schema(
    type: 'object',
    properties: [
        'id' => new OA\Schema(description: 'Session identifier', type: 'string', format: 'uuid'),
        'status' => new OA\Schema(
            description: '`preparing` until a media worker shows the menu, `menu` while it takes input, `content` while the player plays the title it started (the session stays open, takes a menu call or the end of the title, and returns to `menu` when the disc shows one), or `failed` or `closed`',
            type: 'string',
            enum: [
                DiscMenuStatus::Preparing->value,
                DiscMenuStatus::Menu->value,
                DiscMenuStatus::Content->value,
                DiscMenuStatus::Failed->value,
                DiscMenuStatus::Closed->value,
            ],
        ),
        'revision' => new OA\Schema(
            description: 'Advances with every change of the session; a player applies a session only when its revision is above the one it shows',
            type: 'integer',
            minimum: 0,
        ),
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
                    'stillSeconds' => new OA\Schema(
                        description: 'For mode `still`, how long the disc holds the last frame before it continues by itself; null holds it until input',
                        type: 'number',
                        nullable: true,
                        minimum: 0,
                    ),
                ],
                required: ['sequence', 'mode', 'aspect', 'width', 'height', 'ready', 'stillSeconds'],
            ),
        ),
        'overlay' => new OA\Schema(
            description: 'The composed subpicture and button highlight; its image is fetched by revision',
            type: 'object',
            nullable: true,
            properties: [
                'revision' => new OA\Schema(type: 'integer', minimum: 1),
                'presentation' => new OA\Schema(
                    description: 'Sequence of the presentation it belongs to; 0 is a plane without one: a Blu-ray pop-up menu over the playing title, or a BD-J menu drawn without a playlist, shown over black',
                    type: 'integer',
                    minimum: 0,
                ),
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
                'width' => new OA\Schema(description: 'Image width in coded pixels', type: 'integer', minimum: 0),
                'height' => new OA\Schema(description: 'Image height in coded pixels', type: 'integer', minimum: 0),
                'popup' => new OA\Schema(
                    description: 'Whether this is a Blu-ray pop-up menu over the playing title; the session stays in `content` and takes menu input while it is open',
                    type: 'boolean',
                ),
                'actionUrl' => new OA\Schema(
                    description: 'Path of the image with the selected button in its activated colours, shown from activation until the next overlay or presentation; null when the button has no distinct activated state. Fetch it with the session\'s `requestId`.',
                    type: 'string',
                    nullable: true,
                ),
            ],
            required: ['revision', 'presentation', 'button', 'buttons', 'width', 'height', 'popup', 'actionUrl'],
        ),
        'title' => new OA\Schema(
            description: 'The title the authored navigation started, as the Video and position that play it',
            type: 'object',
            nullable: true,
            properties: [
                'videoPublicId' => new OA\Schema(
                    type: 'string',
                    minLength: PublicId::LENGTH,
                    maxLength: PublicId::LENGTH,
                    pattern: PublicId::SCHEMA_PATTERN,
                ),
                'number' => new OA\Schema(
                    description: 'The disc\'s title number; a menu call from playback and the end of the title name it',
                    type: 'integer',
                    minimum: DiscMenuControl::MIN_TITLE,
                    maximum: DiscMenuControl::MAX_TITLE,
                ),
                'sequence' => new OA\Schema(
                    description: 'Counts the titles this session started; a higher one is a new start, even of the same title',
                    type: 'integer',
                    minimum: 1,
                ),
                'chapter' => new OA\Schema(type: 'integer', minimum: 1),
                'startSeconds' => new OA\Schema(description: 'Where playback starts on the title\'s timeline', type: 'number', minimum: 0),
                'audioStream' => new OA\Schema(
                    description: 'The disc\'s logical audio stream number active at the start, from 0',
                    type: 'integer',
                    nullable: true,
                    minimum: 0,
                ),
                'audioLanguage' => new OA\Schema(description: 'Language of that audio stream: ISO 639-1 on a DVD, ISO 639-2 on a Blu-ray', type: 'string', nullable: true),
                'subtitleStream' => new OA\Schema(
                    description: 'The disc\'s logical subpicture stream shown at the start, from 0; null when subtitles are off',
                    type: 'integer',
                    nullable: true,
                    minimum: 0,
                ),
                'subtitleLanguage' => new OA\Schema(description: 'Language of that subtitle stream: ISO 639-1 on a DVD, ISO 639-2 on a Blu-ray', type: 'string', nullable: true),
            ],
            required: [
                'videoPublicId',
                'number',
                'sequence',
                'chapter',
                'startSeconds',
                'audioStream',
                'audioLanguage',
                'subtitleStream',
                'subtitleLanguage',
            ],
        ),
        'error' => new OA\Schema(description: 'Why the session failed', type: 'string', nullable: true),
    ],
    required: ['id', 'status', 'revision', 'presentations', 'overlay', 'title', 'error'],
    component: 'DiscMenuSession',
)]
/** The session as the HTTP routes answer it; the WebSocket push carries the same document. */
final class DiscMenuSessionResource extends AbstractResource
{
    public static function from(mixed $source): array
    {
        assert($source instanceof DiscMenuSessionView);

        return $source->toArray();
    }
}
