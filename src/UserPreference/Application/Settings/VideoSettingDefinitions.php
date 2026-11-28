<?php

declare(strict_types=1);

namespace App\UserPreference\Application\Settings;

use App\Shared\Application\Port\SettingDefinitionProviderInterface;
use App\Shared\Domain\Model\Setting\SettingDefinition;
use App\Shared\Domain\Model\Setting\SettingScope;
use App\Shared\Domain\Model\Setting\SettingValueType;

final class VideoSettingDefinitions implements SettingDefinitionProviderInterface
{
    public const string AUTOPLAY = 'video.autoplay_next_episode';

    public function definitions(): iterable
    {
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
