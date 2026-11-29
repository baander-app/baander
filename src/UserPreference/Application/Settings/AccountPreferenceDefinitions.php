<?php

declare(strict_types=1);

namespace App\UserPreference\Application\Settings;

use App\Shared\Application\Port\SettingDefinitionProviderInterface;
use App\Shared\Domain\Model\Setting\SettingDefinition;
use App\Shared\Domain\Model\Setting\SettingScope;
use App\Shared\Domain\Model\Setting\SettingValueType;

final class AccountPreferenceDefinitions implements SettingDefinitionProviderInterface
{
    public const string THEME_MOOD = 'preferences.theme_mood';
    public const string ACCENT_COLOR = 'preferences.accent_color';
    public const string THEME_MOOD_DEFAULT = 'dark';
    public const string ACCENT_COLOR_DEFAULT = 'violet';
    public const array THEME_MOODS = ['dark', 'warm', 'cool', 'balanced'];
    public const int ACCENT_COLOR_MAX_LENGTH = 32;

    public function definitions(): iterable
    {
        yield new SettingDefinition(
            key: self::THEME_MOOD,
            type: SettingValueType::Enum,
            scope: SettingScope::User,
            label: 'Theme mood',
            description: 'Color mood of the interface.',
            group: 'Appearance',
            default: self::THEME_MOOD_DEFAULT,
            allowedValues: self::THEME_MOODS,
            editRole: SettingDefinition::ROLE_USER,
            featureManaged: true,
        );
        yield new SettingDefinition(
            key: self::ACCENT_COLOR,
            type: SettingValueType::String,
            scope: SettingScope::User,
            label: 'Accent color',
            description: 'Accent color of the interface.',
            group: 'Appearance',
            default: self::ACCENT_COLOR_DEFAULT,
            editRole: SettingDefinition::ROLE_USER,
            featureManaged: true,
            minLength: 1,
            maxLength: self::ACCENT_COLOR_MAX_LENGTH,
        );
        foreach (VersionedPreference::cases() as $preference) {
            yield new SettingDefinition(
                key: $preference->key(),
                type: SettingValueType::Document,
                scope: SettingScope::User,
                label: ucfirst($preference->value) . ' preferences',
                description: ucfirst($preference->value) . ' preferences with revision history.',
                group: 'Preferences',
                editRole: SettingDefinition::ROLE_USER,
                featureManaged: true,
            );
        }
    }
}
