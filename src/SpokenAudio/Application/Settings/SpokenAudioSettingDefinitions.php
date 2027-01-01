<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\Settings;

use App\Shared\Application\Port\SettingDefinitionProviderInterface;
use App\Shared\Domain\Model\Setting\SettingDefinition;
use App\Shared\Domain\Model\Setting\SettingScope;
use App\Shared\Domain\Model\Setting\SettingValueType;
use App\SpokenAudio\Domain\ValueObject\ListeningSpeed;

final class SpokenAudioSettingDefinitions implements SettingDefinitionProviderInterface
{
    public const string SUBSCRIBE = 'podcast.subscribe';
    public const string MAX_SUBSCRIPTIONS = 'podcast.max_subscriptions';
    public const string AHEAD = 'podcast.ahead';
    public const string STORAGE_GIB = 'podcast.storage_gib';

    private const string PODCASTS = 'Podcasts';

    public function definitions(): iterable
    {
        $speeds = range(ListeningSpeed::MIN, ListeningSpeed::MAX, ListeningSpeed::STEP);

        yield new SettingDefinition(
            key: 'spoken_audio.speed_percent',
            type: SettingValueType::Enum,
            scope: SettingScope::User,
            label: 'Playback speed of audiobooks and podcasts',
            description: 'How fast books and shows play that have no speed of their own.',
            group: 'Audiobooks',
            default: 100,
            allowedValues: $speeds,
            valueLabels: array_combine($speeds, array_map(static fn (int $speed): string => new ListeningSpeed($speed)->factor() . '×', $speeds)),
            editRole: SettingDefinition::ROLE_USER,
        );

        yield new SettingDefinition(
            key: self::SUBSCRIBE,
            type: SettingValueType::Boolean,
            scope: SettingScope::User,
            label: 'May subscribe to podcasts',
            description: 'Let this user add podcasts by their address to a library that Bånder keeps itself. Only a super admin changes it.',
            group: self::PODCASTS,
            default: true,
        );

        yield new SettingDefinition(
            key: self::MAX_SUBSCRIPTIONS,
            type: SettingValueType::Integer,
            scope: SettingScope::System,
            label: 'Podcasts per user',
            description: 'How many podcasts one user may subscribe to. A lowered number ends no subscription.',
            group: self::PODCASTS,
            default: 100,
            min: 1,
            max: 1000,
        );

        yield new SettingDefinition(
            key: self::AHEAD,
            type: SettingValueType::Integer,
            scope: SettingScope::System,
            label: 'Episodes fetched ahead',
            description: 'How many of the newest episodes of each podcast the server fetches before anybody plays them. 0 fetches an episode only when somebody plays it.',
            group: self::PODCASTS,
            default: 3,
            min: 0,
            max: 50,
        );

        yield new SettingDefinition(
            key: self::STORAGE_GIB,
            type: SettingValueType::Integer,
            scope: SettingScope::System,
            label: 'Podcast storage',
            description: 'How many gibibytes the fetched episodes may take on the server. When it is full, the files that nobody has heard for the longest time go; their episodes stay in the lists.',
            group: self::PODCASTS,
            default: 50,
            min: 1,
        );
    }
}
