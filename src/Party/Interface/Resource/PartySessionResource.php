<?php

declare(strict_types=1);

namespace App\Party\Interface\Resource;

use App\Party\Application\DTO\PartyItemView;
use App\Party\Application\DTO\PartyQueueItemView;
use App\Party\Application\DTO\PartySessionView;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Interface\Resource\AbstractResource;
use DateTimeImmutable;
use DateTimeZone;
use OpenApi\Spec as OA;

#[OA\Schema(
    description: 'A party and its timeline at `serverTime`. While the party plays, its position at an instant t on the server clock is `anchorPosition` plus the seconds from `anchorAt` to t; otherwise it is `anchorPosition`.',
    type: 'object',
    properties: [
        'publicId' => new OA\Schema(
            description: 'Public identifier',
            type: 'string',
            minLength: PublicId::LENGTH,
            maxLength: PublicId::LENGTH,
            pattern: PublicId::SCHEMA_PATTERN,
        ),
        'kind' => new OA\Schema(description: 'What the party plays: videos in a watch party, songs in a jam', type: 'string', enum: ['watch_party', 'jam']),
        'hostUserId' => new OA\Schema(
            description: 'Host user public ID; null once the host\'s account is gone, and while nobody left may host the party, which then ends with its current item',
            type: 'string',
            nullable: true,
            minLength: PublicId::LENGTH,
            maxLength: PublicId::LENGTH,
            pattern: PublicId::SCHEMA_PATTERN,
        ),
        'videoId' => new OA\Schema(
            description: 'Public ID of the current item\'s video; null without a current item, for a song, or once the video is gone',
            type: 'string',
            nullable: true,
            minLength: PublicId::LENGTH,
            maxLength: PublicId::LENGTH,
            pattern: PublicId::SCHEMA_PATTERN,
        ),
        'maxMembers' => new OA\Schema(description: 'Maximum members allowed', type: 'integer'),
        'revision' => new OA\Schema(description: 'Counts the changes members have seen; a state with a lower revision is older', type: 'integer', minimum: 0),
        'controlShared' => new OA\Schema(description: 'Whether every member controls playback, not only the host', type: 'boolean'),
        'waitForEveryone' => new OA\Schema(description: 'Whether a following member who buffers holds the party, for up to 30 s', type: 'boolean'),
        'playbackState' => new OA\Schema(
            description: 'Playback state; a hold pauses the party',
            type: 'string',
            enum: ['playing', 'paused', 'stopped'],
        ),
        'anchorPosition' => new OA\Schema(
            description: 'Position in the current item, in seconds, at `anchorAt`',
            type: 'number',
        ),
        'anchorAt' => new OA\Schema(
            description: 'Server instant at which the timeline last took its position, with milliseconds; null before it ever did',
            type: 'string',
            format: 'date-time',
            nullable: true,
        ),
        'currentPosition' => new OA\Schema(
            description: 'Position in the current item, in seconds, at `serverTime`',
            type: 'number',
        ),
        'serverTime' => new OA\Schema(
            description: 'Server instant the party was read at, with milliseconds, on the clock of `anchorAt` and `party.time`',
            type: 'string',
            format: 'date-time',
        ),
        'stateDeadlineKind' => new OA\Schema(
            description: 'What ends at `stateDeadlineAt`: the wait for players to load a new item, the countdown to the next item, a hold for a buffering member, or the party\'s last item when nobody may host it',
            type: 'string',
            enum: ['item_start', 'countdown', 'hold', 'tail_end'],
            nullable: true,
        ),
        'stateDeadlineAt' => new OA\Schema(
            description: 'Server instant of the state deadline, with milliseconds',
            type: 'string',
            format: 'date-time',
            nullable: true,
        ),
        'currentItem' => new OA\Schema(
            description: 'The queue item the timeline stands on; null without one',
            type: 'object',
            nullable: true,
            properties: [
                'publicId' => new OA\Schema(
                    type: 'string',
                    minLength: PublicId::LENGTH,
                    maxLength: PublicId::LENGTH,
                    pattern: PublicId::SCHEMA_PATTERN,
                ),
                'mediaKind' => new OA\Schema(type: 'string', enum: ['video', 'song']),
                'mediaId' => new OA\Schema(
                    description: 'Public ID of the video or song; null once the media is gone',
                    type: 'string',
                    nullable: true,
                    minLength: PublicId::LENGTH,
                    maxLength: PublicId::LENGTH,
                    pattern: PublicId::SCHEMA_PATTERN,
                ),
                'state' => new OA\Schema(description: 'Queued until the timeline finishes the item', type: 'string', enum: ['queued', 'played', 'skipped']),
                'duration' => new OA\Schema(description: 'Catalogue length in seconds; null when the catalogue holds none, and a member\'s report that the media ended ends the item', type: 'number', nullable: true),
            ],
            required: ['publicId', 'mediaKind', 'mediaId', 'state', 'duration'],
        ),
        'isActive' => new OA\Schema(description: 'Whether the session is active', type: 'boolean'),
        'members' => new OA\Schema(
            description: 'The party\'s members; present when the whole party is read, absent from a listing',
            type: 'array',
            items: new OA\Schema(ref: PartyMemberResource::class),
        ),
        'queue' => new OA\Schema(
            description: 'Every item of the party\'s queue in queue order: those that played or were skipped, the current item, and those waiting for their turn. Present when the whole party is read, absent from a listing',
            type: 'array',
            items: new OA\Schema(
                type: 'object',
                properties: [
                    'publicId' => new OA\Schema(
                        type: 'string',
                        minLength: PublicId::LENGTH,
                        maxLength: PublicId::LENGTH,
                        pattern: PublicId::SCHEMA_PATTERN,
                    ),
                    'mediaKind' => new OA\Schema(type: 'string', enum: ['video', 'song']),
                    'mediaId' => new OA\Schema(
                        description: 'Public ID of the video or song; null once the media is gone, which makes the item unavailable: its turn passes it over as skipped',
                        type: 'string',
                        nullable: true,
                        minLength: PublicId::LENGTH,
                        maxLength: PublicId::LENGTH,
                        pattern: PublicId::SCHEMA_PATTERN,
                    ),
                    'state' => new OA\Schema(description: 'Queued until the timeline finishes the item', type: 'string', enum: ['queued', 'played', 'skipped']),
                    'title' => new OA\Schema(description: 'The title the item had when it was added', type: 'string'),
                    'subtitle' => new OA\Schema(description: 'The song\'s artist, or the series an episode belongs to, when it was added', type: 'string', nullable: true),
                    'addedBy' => new OA\Schema(
                        description: 'Public ID of the member who added the item; null once their account is gone',
                        type: 'string',
                        nullable: true,
                        minLength: PublicId::LENGTH,
                        maxLength: PublicId::LENGTH,
                        pattern: PublicId::SCHEMA_PATTERN,
                    ),
                    'addedByName' => new OA\Schema(description: 'The name of the member who added the item, when they added it', type: 'string', nullable: true),
                ],
                required: ['publicId', 'mediaKind', 'mediaId', 'state', 'title', 'subtitle', 'addedBy', 'addedByName'],
            ),
        ),
        'createdAt' => new OA\Schema(
            description: 'Creation timestamp',
            type: 'string',
            format: 'date-time',
        ),
        'updatedAt' => new OA\Schema(
            description: 'Last update timestamp',
            type: 'string',
            format: 'date-time',
        ),
        'roomId' => new OA\Schema(
            description: 'Public ID of the party room the party runs in; null without one, and once the room is deleted',
            type: 'string',
            nullable: true,
            minLength: PublicId::LENGTH,
            maxLength: PublicId::LENGTH,
            pattern: PublicId::SCHEMA_PATTERN,
        ),
        'roomName' => new OA\Schema(description: 'The party room\'s name as it is now; null when `roomId` is', type: 'string', nullable: true),
    ],
    required: [
        'publicId',
        'kind',
        'hostUserId',
        'videoId',
        'maxMembers',
        'revision',
        'controlShared',
        'waitForEveryone',
        'playbackState',
        'anchorPosition',
        'anchorAt',
        'currentPosition',
        'serverTime',
        'stateDeadlineKind',
        'stateDeadlineAt',
        'currentItem',
        'isActive',
        'createdAt',
        'updatedAt',
        'roomId',
        'roomName',
    ],
    component: 'PartySessionResource',
)]
final class PartySessionResource extends AbstractResource
{
    public static function from(mixed $source): array
    {
        assert($source instanceof PartySessionView);
        $view = $source;
        $source = $view->model;

        $resource = [
            'publicId' => $source->getPublicId()->toString(),
            'kind' => $source->getKind()->value,
            'hostUserId' => $view->hostUserId?->toString(),
            'videoId' => $view->videoId?->toString(),
            'maxMembers' => $source->getMaxMembers(),
            'revision' => $source->getRevision(),
            'controlShared' => $source->isControlShared(),
            'waitForEveryone' => $source->waitsForEveryone(),
            'playbackState' => $source->getPlaybackState()->value,
            'anchorPosition' => $source->getAnchorPosition(),
            'anchorAt' => self::instant($source->getAnchorAt()),
            'currentPosition' => $source->positionAt($view->observedAt),
            'serverTime' => self::instant($view->observedAt),
            'stateDeadlineKind' => $source->getStateDeadlineKind()?->value,
            'stateDeadlineAt' => self::instant($source->getStateDeadlineAt()),
            'currentItem' => $view->currentItem === null ? null : self::item($view->currentItem),
            'isActive' => $source->isActive(),
            'createdAt' => $source->getCreatedAt()->format(\DateTimeInterface::ATOM),
            'updatedAt' => $source->getUpdatedAt()->format(\DateTimeInterface::ATOM),
            'roomId' => $view->roomId?->toString(),
            'roomName' => $view->roomName,
        ];

        if ($view->members !== null) {
            $resource['members'] = PartyMemberResource::collection($view->members);
        }
        if ($view->queue !== null) {
            $resource['queue'] = array_map(self::queueItem(...), $view->queue);
        }

        return $resource;
    }

    /** An instant on the server clock in UTC with milliseconds, which browsers parse exactly. */
    public static function instant(?DateTimeImmutable $instant): ?string
    {
        return $instant?->setTimezone(new DateTimeZone('UTC'))->format(\DateTimeInterface::RFC3339_EXTENDED);
    }

    /**
     * A queue item with what it showed when it was added; a recap lists its items the same way.
     *
     * @return array<string, mixed>
     */
    public static function queueItem(PartyQueueItemView $item): array
    {
        return [
            'publicId' => $item->publicId->toString(),
            'mediaKind' => $item->mediaKind->value,
            'mediaId' => $item->mediaId?->toString(),
            'state' => $item->state->value,
            'title' => $item->title,
            'subtitle' => $item->subtitle,
            'addedBy' => $item->addedBy?->toString(),
            'addedByName' => $item->addedByName,
        ];
    }

    /** @return array<string, mixed> */
    private static function item(PartyItemView $item): array
    {
        return [
            'publicId' => $item->publicId->toString(),
            'mediaKind' => $item->mediaKind->value,
            'mediaId' => $item->mediaId?->toString(),
            'state' => $item->state->value,
            'duration' => $item->duration,
        ];
    }
}
