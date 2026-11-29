<?php

declare(strict_types=1);

namespace App\UserPreference\Infrastructure\Doctrine;

use App\Shared\Infrastructure\Doctrine\EventListener\ForeignKeyDeclaration;
use App\Shared\Infrastructure\Doctrine\EventListener\ForeignKeyDeclarationProviderInterface;

/** Owner constraints for preference tables mapped with scalar user IDs. */
final class UserPreferenceForeignKeys implements ForeignKeyDeclarationProviderInterface
{
    private const TABLES = [
        'audio_preferences',
        'player_preferences',
        'layout_preferences',
        'user_sidebar_configs',
        'user_accent_colors',
        'eq_device_profiles',
        'eq_output_assignments',
        'eq_profile_recoveries',
        'preference_history',
        'user_theme_moods',
        'user_settings',
        'member_series_subtitle_preferences',
    ];

    public function foreignKeys(): iterable
    {
        yield new ForeignKeyDeclaration('fk_member_series_subtitle_preferences_series_id', 'member_series_subtitle_preferences', 'series_id', 'tv_series', 'id', 'CASCADE');
        foreach (self::TABLES as $table) {
            yield new ForeignKeyDeclaration('fk_' . $table . '_user_id', $table, 'user_id', 'users', 'id', 'CASCADE');
        }
    }
}
