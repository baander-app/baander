<?php

declare(strict_types=1);

namespace App\Party\Application\Settings;

use App\Shared\Application\Port\SettingDefinitionProviderInterface;
use App\Shared\Domain\Model\Setting\SettingDefinition;
use App\Shared\Domain\Model\Setting\SettingScope;
use App\Shared\Domain\Model\Setting\SettingValueType;

final class PartySettingDefinitions implements SettingDefinitionProviderInterface
{
    public const string ENABLED = 'party.enabled';
    public const string MAX_MEMBERS = 'party.max_members';
    public const string MAX_CONCURRENT = 'party.max_concurrent';
    public const string MAX_TRANSCODE_SLOTS = 'party.max_transcode_slots';
    public const string COUNT_IN_HISTORY = 'party.count_in_history';
    public const string MAY_HOST = 'party.may_host';

    private const string GROUP = 'Parties';

    public function definitions(): iterable
    {
        yield new SettingDefinition(
            key: self::ENABLED,
            type: SettingValueType::Boolean,
            scope: SettingScope::System,
            label: 'Parties',
            description: 'Let users start and join parties. Switching them off refuses new parties and joins; parties already running continue until they end.',
            group: self::GROUP,
            default: true,
        );

        // A join applies the smaller of this and the size the party was created with, which the
        // create request bounds at 50, so a larger limit would change nothing.
        yield new SettingDefinition(
            key: self::MAX_MEMBERS,
            type: SettingValueType::Integer,
            scope: SettingScope::System,
            label: 'Largest party',
            description: 'How many people one party admits, its host included. A lowered limit refuses the next join and removes nobody.',
            group: self::GROUP,
            default: 50,
            min: 2,
            max: 50,
        );

        yield new SettingDefinition(
            key: self::MAX_CONCURRENT,
            type: SettingValueType::Integer,
            scope: SettingScope::System,
            label: 'Parties at once',
            description: 'How many parties may run at the same time. A new party past it is refused until one ends.',
            group: self::GROUP,
            default: 10,
            min: 1,
        );

        yield new SettingDefinition(
            key: self::MAX_TRANSCODE_SLOTS,
            type: SettingValueType::Integer,
            scope: SettingScope::System,
            label: 'Transcode slots per party',
            description: 'How many transcode slots the members of one party may hold at once. A member who needs another encode is told that no stream is free.',
            group: self::GROUP,
            default: 4,
            min: 1,
            enforced: false,
        );

        yield new SettingDefinition(
            key: self::COUNT_IN_HISTORY,
            type: SettingValueType::Boolean,
            scope: SettingScope::User,
            label: 'Count party playback in history',
            description: 'Mark what you play in a party as played, as when you play it on your own.',
            group: self::GROUP,
            default: true,
            editRole: SettingDefinition::ROLE_USER,
            enforced: false,
        );

        yield new SettingDefinition(
            key: self::MAY_HOST,
            type: SettingValueType::Boolean,
            scope: SettingScope::User,
            label: 'May host parties',
            description: 'Let this user start parties. Only a super admin changes it.',
            group: self::GROUP,
            default: true,
        );
    }
}
