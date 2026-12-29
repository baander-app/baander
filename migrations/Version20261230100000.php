<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261230100000 extends AbstractMigration
{
    private const array COMMANDS = ['prepare', 'quiesce', 'start', 'stop', 'play', 'pause', 'seek', 'load', 'observe', 'volume', 'queue', 'advance', 'subtitle'];
    private const array CONTROLS = ['play', 'pause', 'seek', 'load', 'stop', 'volume', 'queue', 'advance', 'subtitle'];
    /** What a session without a runner takes. */
    private const array RETAINED = ['load', 'play', 'pause', 'seek', 'stop', 'queue'];
    private const array REJECTION_REASONS = [
        'source_color_metadata_unavailable', 'video_pixel_format_unsupported', 'video_bit_depth_unsupported',
        'video_hdr_unsupported', 'subtitle_burn_in_required', 'video_codec_unsupported', 'video_dimensions_unsupported',
        'audio_codec_unsupported', 'audio_channels_unsupported', 'source_stream_metadata_unavailable',
        'audio_stream_selection_requires_remux', 'container_unsupported', 'audio_stream_unavailable',
        'audio_transcoding_disabled', 'destination_media_unsupported', 'subtitle_delivery_unsupported',
        'browser_rejected_source', 'media_unavailable', 'unknown', 'subtitle_unavailable',
        'subtitle_selection_required', 'declined_at_destination', 'destination_busy',
    ];

    public function getDescription(): string
    {
        return 'Let a playback session hold a book or an episode, and the rate it plays at';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE listening_sessions ADD rate double precision DEFAULT 1 NOT NULL');
        $this->addSql('ALTER TABLE listening_sessions ADD CONSTRAINT chk_listening_sessions_rate CHECK (rate BETWEEN 0.5 AND 3)');
        $this->allow(
            [...self::COMMANDS, 'rate'],
            [...self::CONTROLS, 'rate'],
            [...self::RETAINED, 'subtitle', 'rate'],
            [...self::REJECTION_REASONS, 'audio_too_long_to_convert'],
            ['song', 'video', 'spoken'],
        );
    }

    public function down(Schema $schema): void
    {
        $this->addSql("DELETE FROM receiver_playback_grants WHERE media_kind = 'spoken'");
        $this->addSql("DELETE FROM playback_commands WHERE type = 'rate' OR payload->'media'->>'kind' = 'spoken' OR (type = 'subtitle' AND outcome = 'retained')");
        $this->addSql("UPDATE playback_commands SET rejection_reason = 'unknown' WHERE rejection_reason = 'audio_too_long_to_convert'");
        $this->addSql("UPDATE listening_sessions SET media = NULL, position = 0 WHERE media->>'kind' = 'spoken'");
        $this->allow(self::COMMANDS, self::CONTROLS, self::RETAINED, self::REJECTION_REASONS, ['song', 'video']);
        $this->addSql('ALTER TABLE listening_sessions DROP COLUMN rate');
    }

    /**
     * @param list<string> $commands
     * @param list<string> $controls
     * @param list<string> $retained
     * @param list<string> $reasons
     * @param list<string> $kinds
     */
    private function allow(array $commands, array $controls, array $retained, array $reasons, array $kinds): void
    {
        $in = static fn(array $words): string => "('" . implode("', '", $words) . "')";
        $this->replaceCheck('playback_commands', 'playback_commands_type_check', 'type IN ' . $in($commands));
        $this->replaceCheck('playback_commands', 'chk_playback_commands_authority', <<<SQL
            (
                incarnation_id IS NULL AND epoch IS NULL AND outcome IS NOT NULL AND outcome = 'retained'
                AND acknowledged_at IS NOT NULL AND type IN {$in($retained)})
            OR (incarnation_id IS NOT NULL AND epoch IS NOT NULL AND epoch > 0)
            SQL);
        $this->replaceCheck('playback_commands', 'chk_playback_commands_rejection_reason', <<<SQL
            rejection_reason IS NULL
            OR (outcome IS NOT NULL AND outcome = 'rejected' AND rejection_reason IN {$in($reasons)})
            SQL);
        $this->replaceCheck('receiver_playback_grants', 'receiver_playback_grants_media_kind_check', 'media_kind IN ' . $in($kinds));
        // A query finds this partial index only when it names the same types.
        $this->addSql('DROP INDEX idx_playback_commands_pending_controls');
        $this->addSql(<<<SQL
            CREATE INDEX idx_playback_commands_pending_controls ON playback_commands (session_id, created_at)
                WHERE acknowledged_at IS NULL AND type IN {$in($controls)}
            SQL);
    }

    private function replaceCheck(string $table, string $name, string $condition): void
    {
        $this->addSql("ALTER TABLE {$table} DROP CONSTRAINT {$name}");
        $this->addSql("ALTER TABLE {$table} ADD CONSTRAINT {$name} CHECK ({$condition})");
    }
}
