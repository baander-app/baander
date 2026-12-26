<?php

declare(strict_types=1);

namespace App\Auth\Interface\Resource;

use App\Auth\Application\DTO\RecordedAccount;
use App\Auth\Application\DTO\RecordedAdministratorAction;
use App\Shared\Application\Port\AdministratorAction;
use App\Shared\Interface\Resource\AbstractResource;
use OpenApi\Spec as OA;

#[OA\Schema(
    type: 'object',
    properties: [
        'action' => new OA\Schema(
            type: 'string',
            enum: [
                AdministratorAction::PartyEnded->value,
                AdministratorAction::PartyMemberRemoved->value,
                AdministratorAction::PartyRoomDeleted->value,
                AdministratorAction::RateLimitersCleared->value,
                AdministratorAction::UserSettingChanged->value,
                AdministratorAction::PersonChanged->value,
            ],
        ),
        'occurredAt' => new OA\Schema(type: 'string', format: 'date-time'),
        'byConsole' => new OA\Schema(description: 'Whether a console command took the action', type: 'boolean'),
        'actor' => new OA\Schema(
            ref: RecordedAccountResource::class,
            description: 'The administrator; null for the console and for a deleted account',
            nullable: true,
        ),
        'affectedUser' => new OA\Schema(
            ref: RecordedAccountResource::class,
            description: 'The user the action affected; null when it affected none and for a deleted account',
            nullable: true,
        ),
        'subjectId' => new OA\Schema(
            description: 'Public ID of the party, room or person, which may no longer exist',
            type: 'string',
            nullable: true,
        ),
        'details' => new OA\Schema(
            description: 'party_member_removed: member. rate_limiters_cleared: limiters, failed. user_setting_changed: key, oldValue, newValue. person_changed: operation.',
            type: 'object',
            additionalProperties: true,
        ),
    ],
    required: ['action', 'occurredAt', 'byConsole', 'actor', 'affectedUser', 'subjectId', 'details'],
    component: 'AdministratorActionResource',
)]
final class AdministratorActionResource extends AbstractResource
{
    public static function from(mixed $source): array
    {
        assert($source instanceof RecordedAdministratorAction);

        return [
            'action' => $source->action->value,
            'occurredAt' => $source->occurredAt->format(\DateTimeInterface::ATOM),
            'byConsole' => $source->byConsole,
            'actor' => self::account($source->actor),
            'affectedUser' => self::account($source->affectedUser),
            'subjectId' => $source->subject?->toString(),
            'details' => (object) $source->details,
        ];
    }

    /** @return array<string, mixed>|null */
    private static function account(?RecordedAccount $account): ?array
    {
        return $account === null ? null : RecordedAccountResource::from($account);
    }
}
