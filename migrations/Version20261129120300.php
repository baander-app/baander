<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261129120300 extends AbstractMigration
{
    private const array REASONS = [
        'source_color_metadata_unavailable',
        'video_pixel_format_unsupported',
        'video_bit_depth_unsupported',
        'video_hdr_unsupported',
        'subtitle_burn_in_required',
        'video_codec_unsupported',
        'video_dimensions_unsupported',
        'audio_codec_unsupported',
        'audio_channels_unsupported',
        'source_stream_metadata_unavailable',
        'audio_stream_selection_requires_remux',
        'container_unsupported',
        'audio_stream_unavailable',
        'audio_transcoding_disabled',
        'destination_media_unsupported',
        'subtitle_delivery_unsupported',
        'browser_rejected_source',
        'media_unavailable',
        'unknown',
        'subtitle_unavailable',
        'subtitle_selection_required',
    ];

    public function getDescription(): string
    {
        return 'Preserve unavailable and unselected subtitles as playback rejection reasons.';
    }

    public function up(Schema $schema): void
    {
        // Replacing this check takes ACCESS EXCLUSIVE and validates the existing rows.
        $this->addSql("SET LOCAL lock_timeout = '2s'");
        $reasons = self::REASONS
            |> (static fn (array $values): array => array_map(static fn (string $value): string => "'{$value}'", $values))
            |> (static fn (array $values): string => implode(', ', $values));
        $this->addSql(<<<SQL
            ALTER TABLE playback_commands
                DROP CONSTRAINT chk_playback_commands_rejection_reason,
                ADD CONSTRAINT chk_playback_commands_rejection_reason CHECK (
                    rejection_reason IS NULL OR (
                        outcome IS NOT NULL AND outcome = 'rejected' AND rejection_reason IN ({$reasons})
                    )
                )
            SQL);
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Removing subtitle rejection reasons would discard recorded playback outcomes.');
    }
}
