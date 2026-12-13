<?php

declare(strict_types=1);

namespace App\Party\Interface\Resource;

use App\Party\Application\DTO\PartyOverview;
use App\Party\Application\DTO\PartyOverviewMember;
use App\Party\Application\DTO\PartyQueueItemView;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Interface\Resource\AbstractResource;
use OpenApi\Spec as OA;

#[OA\Schema(
    description: 'A party as a super admin oversees it. Reading it does not make the reader a member, and its members see no change.',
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
            description: 'Host user public ID; null while nobody hosts the party, and once the host\'s account is gone',
            type: 'string',
            nullable: true,
            minLength: PublicId::LENGTH,
            maxLength: PublicId::LENGTH,
            pattern: PublicId::SCHEMA_PATTERN,
        ),
        'hostName' => new OA\Schema(description: 'The host\'s display name; null when `hostUserId` is', type: 'string', nullable: true),
        'currentItem' => new OA\Schema(
            description: 'The queue item the timeline stands on, as it showed when it was added; null without one',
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
                'title' => new OA\Schema(description: 'The title the item had when it was added', type: 'string'),
                'subtitle' => new OA\Schema(description: 'The song\'s artist, or the series an episode belongs to, when it was added', type: 'string', nullable: true),
            ],
            required: ['publicId', 'mediaKind', 'mediaId', 'title', 'subtitle'],
        ),
        'playbackState' => new OA\Schema(description: 'Playback state; a hold pauses the party', type: 'string', enum: ['playing', 'paused', 'stopped']),
        'members' => new OA\Schema(
            description: 'The live members, or for an ended party those it ended with, in joining order',
            type: 'array',
            items: new OA\Schema(
                type: 'object',
                properties: [
                    'userId' => new OA\Schema(
                        description: 'User public ID',
                        type: 'string',
                        minLength: PublicId::LENGTH,
                        maxLength: PublicId::LENGTH,
                        pattern: PublicId::SCHEMA_PATTERN,
                    ),
                    'name' => new OA\Schema(description: 'The user\'s display name', type: 'string'),
                    'role' => new OA\Schema(type: 'string', enum: ['host', 'member']),
                    'state' => new OA\Schema(
                        description: 'Following the party, stepped out to play on their own, or away because their following device stopped reporting',
                        type: 'string',
                        enum: ['following', 'stepped_out', 'away'],
                    ),
                    'joinedAt' => new OA\Schema(type: 'string', format: 'date-time'),
                ],
                required: ['userId', 'name', 'role', 'state', 'joinedAt'],
            ),
        ),
        'maxMembers' => new OA\Schema(description: 'Maximum members allowed', type: 'integer'),
        'startedAt' => new OA\Schema(type: 'string', format: 'date-time'),
        'endedAt' => new OA\Schema(description: 'Null while the party runs', type: 'string', format: 'date-time', nullable: true),
        'endedByAdministrator' => new OA\Schema(
            description: 'Whether an administrator ended the party, through the admin API or `app:party:end`; false while it runs, and when its host ended it or it ended on its own. Only the server log records which administrator',
            type: 'boolean',
        ),
        'runningSeconds' => new OA\Schema(
            description: 'Whole seconds from the party\'s start to its end, or while it runs to the server instant of the read',
            type: 'integer',
            minimum: 0,
        ),
        'transcodeSlotsInUse' => new OA\Schema(
            description: 'The member playbacks that hold one of the party\'s transcode slots, counted as the `party.max_transcode_slots` limit counts them: one per playback whatever its number of quality tiers',
            type: 'integer',
            minimum: 0,
        ),
        'roomId' => new OA\Schema(
            description: 'Public ID of the party room the party was started in; null without one, and once the room is deleted',
            type: 'string',
            nullable: true,
            minLength: PublicId::LENGTH,
            maxLength: PublicId::LENGTH,
            pattern: PublicId::SCHEMA_PATTERN,
        ),
        'roomName' => new OA\Schema(description: 'The party room\'s name; null when `roomId` is', type: 'string', nullable: true),
    ],
    required: [
        'publicId',
        'kind',
        'hostUserId',
        'hostName',
        'currentItem',
        'playbackState',
        'members',
        'maxMembers',
        'startedAt',
        'endedAt',
        'endedByAdministrator',
        'runningSeconds',
        'transcodeSlotsInUse',
        'roomId',
        'roomName',
    ],
    component: 'PartyOverviewResource',
)]
final class PartyOverviewResource extends AbstractResource
{
    public static function from(mixed $source): array
    {
        assert($source instanceof PartyOverview);

        return [
            'publicId' => $source->publicId->toString(),
            'kind' => $source->kind->value,
            'hostUserId' => $source->hostUserId?->toString(),
            'hostName' => $source->hostName,
            'currentItem' => $source->currentItem === null ? null : self::item($source->currentItem),
            'playbackState' => $source->playbackState->value,
            'members' => array_map(self::member(...), $source->members),
            'maxMembers' => $source->maxMembers,
            'startedAt' => $source->startedAt->format(\DateTimeInterface::ATOM),
            'endedAt' => $source->endedAt?->format(\DateTimeInterface::ATOM),
            'endedByAdministrator' => $source->endedByAdministrator,
            'runningSeconds' => $source->runningSeconds(),
            'transcodeSlotsInUse' => $source->transcodeSlotsInUse,
            'roomId' => $source->roomId?->toString(),
            'roomName' => $source->roomName,
        ];
    }

    /** @return array<string, mixed> */
    private static function item(PartyQueueItemView $item): array
    {
        return [
            'publicId' => $item->publicId->toString(),
            'mediaKind' => $item->mediaKind->value,
            'mediaId' => $item->mediaId?->toString(),
            'title' => $item->title,
            'subtitle' => $item->subtitle,
        ];
    }

    /** @return array<string, mixed> */
    private static function member(PartyOverviewMember $member): array
    {
        return [
            'userId' => $member->userId->toString(),
            'name' => $member->name,
            'role' => $member->role->value,
            'state' => $member->state->value,
            'joinedAt' => $member->joinedAt->format(\DateTimeInterface::ATOM),
        ];
    }
}
