<?php

declare(strict_types=1);

namespace App\UserPreference\Infrastructure\Doctrine;

use App\Shared\Infrastructure\Doctrine\EventListener\ForeignKeyDeclaration;
use App\Shared\Infrastructure\Doctrine\EventListener\ForeignKeyDeclarationProviderInterface;

/** Owner constraints for preference tables mapped with scalar user IDs. */
final class UserPreferenceForeignKeys implements ForeignKeyDeclarationProviderInterface
{
    private const TABLES = [
        'user_sidebar_configs',
        'eq_device_profiles',
        'eq_output_assignments',
        'eq_profile_recoveries',
        'preference_history',
        'user_settings',
        'member_series_subtitle_preferences',
        'member_series_audio_preferences',
    ];

    public function foreignKeys(): iterable
    {
        yield new ForeignKeyDeclaration('fk_member_series_subtitle_preferences_series_id', 'member_series_subtitle_preferences', 'series_id', 'tv_series', 'id', 'CASCADE');
        yield new ForeignKeyDeclaration('fk_member_series_audio_preferences_series_id', 'member_series_audio_preferences', 'series_id', 'tv_series', 'id', 'CASCADE');
        foreach (self::TABLES as $table) {
            yield new ForeignKeyDeclaration('fk_' . $table . '_user_id', $table, 'user_id', 'users', 'id', 'CASCADE');
        }
    }
}
