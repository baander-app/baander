<?php

declare(strict_types=1);

namespace App\Party\Interface\Resource;

use App\Party\Application\DTO\PartyMemberView;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Interface\Resource\AbstractResource;
use OpenApi\Spec as OA;

#[OA\Schema(
    properties: [
        'publicId' => new OA\Schema(
            description: 'Public identifier',
            type: 'string',
            minLength: PublicId::LENGTH,
            maxLength: PublicId::LENGTH,
            pattern: PublicId::SCHEMA_PATTERN,
        ),
        'userId' => new OA\Schema(
            description: 'User public ID',
            type: 'string',
            minLength: PublicId::LENGTH,
            maxLength: PublicId::LENGTH,
            pattern: PublicId::SCHEMA_PATTERN,
        ),
        'displayName' => new OA\Schema(description: 'The member\'s display name', type: 'string'),
        'sessionId' => new OA\Schema(
            description: 'Session public ID',
            type: 'string',
            minLength: PublicId::LENGTH,
            maxLength: PublicId::LENGTH,
            pattern: PublicId::SCHEMA_PATTERN,
        ),
        'role' => new OA\Schema(
            description: 'Member role',
            type: 'string',
            enum: ['host', 'member'],
        ),
        'audioProfileId' => new OA\Schema(
            description: 'Playback audio profile token',
            type: 'string',
            nullable: true,
        ),
        'subtitleTrackId' => new OA\Schema(
            description: 'Subtitle track ID',
            type: 'string',
            nullable: true,
        ),
        'joinedAt' => new OA\Schema(
            description: 'Join timestamp',
            type: 'string',
            format: 'date-time',
        ),
        'state' => new OA\Schema(
            description: 'Following the party, stepped out to play on their own, or away because their following device stopped reporting',
            type: 'string',
            enum: ['following', 'stepped_out', 'away'],
        ),
        'syncHealth' => new OA\Schema(
            description: 'What the member\'s following device last reported: in sync, catching up, buffering, or without a stream because the server refused to start one; null before its first report',
            type: 'string',
            enum: ['in_sync', 'catching_up', 'buffering', 'no_stream'],
            nullable: true,
        ),
        'loaded' => new OA\Schema(description: 'Whether the following device has loaded the current item', type: 'boolean'),
        'followDevice' => new OA\Schema(
            description: 'The playback client ID of the device that plays the party for the member, which the `deviceId` of a join or report named. Only the member sees it, in their own entry; it is null in every other member\'s entry, and while no device follows',
            type: 'string',
            nullable: true,
        ),
    ],
    component: 'PartyMemberResource',
)]
final class PartyMemberResource extends AbstractResource
{
    public static function from(mixed $source): array
    {
        assert($source instanceof PartyMemberView);
        $view = $source;
        $source = $view->model;

        return [
            'publicId' => $source->getPublicId()->toString(),
            'userId' => $view->userId->toString(),
            'displayName' => $view->displayName,
            'sessionId' => $view->sessionId->toString(),
            'role' => $view->role->value,
            'audioProfileId' => $source->getAudioProfileId(),
            'subtitleTrackId' => $source->getSubtitleTrackId(),
            'joinedAt' => $source->getJoinedAt()->format(\DateTimeInterface::ATOM),
            'state' => $source->getMemberState()->value,
            'syncHealth' => $source->getSyncHealth()?->value,
            'loaded' => $source->hasLoadedItem(),
            'followDevice' => $view->followDevice(),
        ];
    }
}
