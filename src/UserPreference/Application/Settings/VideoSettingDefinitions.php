<?php

declare(strict_types=1);

namespace App\UserPreference\Application\Settings;

use App\Shared\Application\Port\SettingDefinitionProviderInterface;
use App\Shared\Domain\Model\Setting\SettingDefinition;
use App\Shared\Domain\Model\Setting\SettingScope;
use App\Shared\Domain\Model\Setting\SettingValueType;

final class VideoSettingDefinitions implements SettingDefinitionProviderInterface
{
    public const string SUBTITLE_LANGUAGE = 'video.subtitle_language';
    public const string SUBTITLE_FORCED_ONLY = 'video.subtitle_forced_only';

    public const string AUTOPLAY = 'video.autoplay_next_episode';

    public function definitions(): iterable
    {
        yield new SettingDefinition(
            key: self::SUBTITLE_LANGUAGE,
            type: SettingValueType::String,
            scope: SettingScope::User,
            label: 'Subtitle language',
            description: 'Preferred subtitle language tag, source to follow the source default, or off.',
            group: 'Video playback',
            default: 'source',
            editRole: SettingDefinition::ROLE_USER,
        );
        yield new SettingDefinition(
            key: self::SUBTITLE_FORCED_ONLY,
            type: SettingValueType::Boolean,
            scope: SettingScope::User,
            label: 'Forced subtitles only',
            description: 'Show only a matching forced subtitle track; leave subtitles off when none exists.',
            group: 'Video playback',
            default: false,
            editRole: SettingDefinition::ROLE_USER,
        );
        yield new SettingDefinition(
            key: self::AUTOPLAY,
            type: SettingValueType::Boolean,
            scope: SettingScope::User,
            label: 'Autoplay next episode',
            description: 'Continue to the next episode after the credits countdown.',
            group: 'Video playback',
            default: true,
            editRole: SettingDefinition::ROLE_USER,
        );
        yield new SettingDefinition(
            key: 'video.auto_skip_intro',
            type: SettingValueType::Boolean,
            scope: SettingScope::User,
            label: 'Automatically skip intros',
            description: 'Advance to the end of a known intro when watching a TV episode.',
            group: 'Video playback',
            default: false,
            editRole: SettingDefinition::ROLE_USER,
        );
    }
}
