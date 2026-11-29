<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261129221500 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Consolidate account appearance and versioned preferences into user settings while preserving history.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("SET LOCAL lock_timeout = '2s'");
        $this->addSql('LOCK TABLE user_settings, user_theme_moods, user_accent_colors, audio_preferences, player_preferences, layout_preferences IN ACCESS EXCLUSIVE MODE');
        foreach (['insert', 'update', 'delete'] as $operation) {
            $this->addSql("DROP TRIGGER query_capture_{$operation} ON user_settings");
        }
        $this->addSql('ALTER TABLE user_settings ADD COLUMN version INTEGER DEFAULT NULL');
        $this->addSql('ALTER TABLE user_settings DROP CONSTRAINT chk_user_settings_value_scalar');
        $this->addSql(<<<'SQL'
            ALTER TABLE user_settings ADD CONSTRAINT chk_user_settings_value_version CHECK (
                (version IS NULL AND jsonb_typeof(value) IN ('boolean', 'number', 'string'))
                OR (version IS NOT NULL AND version > 0 AND jsonb_typeof(value) IN ('object', 'array'))
            )
            SQL);
        $this->addSql(<<<'SQL'
            INSERT INTO user_settings (user_id, key, value, updated_at)
            SELECT user_id, 'preferences.theme_mood', to_jsonb(theme_mood), updated_at FROM user_theme_moods
            UNION ALL
            SELECT user_id, 'preferences.accent_color', to_jsonb(accent_color), updated_at FROM user_accent_colors
            SQL);
        foreach (['audio', 'player', 'layout'] as $preference) {
            $this->addSql(<<<SQL
                INSERT INTO user_settings (user_id, key, value, version, updated_at)
                SELECT user_id, 'preferences.{$preference}', payload, version, updated_at FROM {$preference}_preferences
                SQL);
        }
        $this->addSql('DROP TABLE user_theme_moods, user_accent_colors, audio_preferences, player_preferences, layout_preferences');
        foreach ([
            'insert' => 'NEW TABLE AS query_new_rows',
            'update' => 'OLD TABLE AS query_old_rows NEW TABLE AS query_new_rows',
            'delete' => 'OLD TABLE AS query_old_rows',
        ] as $operation => $transition) {
            $event = strtoupper($operation);
            $this->addSql("CREATE TRIGGER query_capture_{$operation} AFTER {$event} ON user_settings REFERENCING {$transition} FOR EACH STATEMENT EXECUTE FUNCTION query_live_capture_users_statement('{user_id,key,value,version}', '{preferences}', '{user}')");
        }
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Splitting consolidated user settings would discard preference changes.');
    }
}
