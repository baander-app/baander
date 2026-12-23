<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261223170000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Name a download\'s subtitle tracks by their keys, keep the device its choices were offered to, count lapsed leases, and index ended estimates.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("SET LOCAL lock_timeout = '2s'");
        // An empty object decodes nothing, so a download made before this column is not offered
        // its choices again when its source changed.
        $this->addSql(<<<'SQL'
            ALTER TABLE offline_downloads
                ADD COLUMN device_capabilities JSONB NOT NULL DEFAULT '{}',
                ADD COLUMN lapsed_leases INT NOT NULL DEFAULT 0
            SQL);
        $this->addSql('ALTER TABLE offline_downloads ALTER COLUMN device_capabilities DROP DEFAULT');
        $this->addSql('ALTER TABLE download_estimates ADD COLUMN lapsed_leases INT NOT NULL DEFAULT 0');
        $this->addSql("CREATE INDEX idx_download_estimates_updated_at ON download_estimates (updated_at) WHERE state IN ('ready', 'failed', 'cancelled')");
        // A stored selection named its subtitles by stream index, which the inventory keys as `s<index>`,
        // and recorded no copied audio track; none is copied where nothing says the device plays it.
        $this->addSql('UPDATE offline_downloads SET selection = ' . self::keyed('selection'));
        $this->addSql("UPDATE download_estimates SET request = jsonb_set(request, '{selection}', " . self::keyed("(request -> 'selection')") . ')');
    }

    public function down(Schema $schema): void
    {
        $this->addSql("SET LOCAL lock_timeout = '2s'");
        $this->addSql('DROP INDEX idx_download_estimates_updated_at');
        $this->addSql('ALTER TABLE download_estimates DROP COLUMN lapsed_leases');
        $this->addSql('ALTER TABLE offline_downloads DROP COLUMN lapsed_leases, DROP COLUMN device_capabilities');
        $this->addSql("UPDATE download_estimates SET request = jsonb_set(request, '{selection}', " . self::indexed("(request -> 'selection')") . ')');
        $this->addSql('UPDATE offline_downloads SET selection = ' . self::indexed('selection'));
    }

    private static function keyed(string $selection): string
    {
        return <<<SQL
            ({$selection} - 'subtitleStreams' - 'burnInSubtitleStream') || jsonb_build_object(
                'copiedAudioStreams', '[]'::jsonb,
                'subtitles', COALESCE((
                    SELECT jsonb_agg('s' || listed.stream ORDER BY listed.position)
                    FROM jsonb_array_elements_text({$selection} -> 'subtitleStreams') WITH ORDINALITY AS listed (stream, position)
                ), '[]'::jsonb),
                'burnInSubtitle', 's' || ({$selection} ->> 'burnInSubtitleStream')
            )
            SQL;
    }

    /** A subtitle in a file beside the video has no stream index, so the earlier fields leave it out. */
    private static function indexed(string $selection): string
    {
        return <<<SQL
            ({$selection} - 'copiedAudioStreams' - 'subtitles' - 'burnInSubtitle') || jsonb_build_object(
                'subtitleStreams', COALESCE((
                    SELECT jsonb_agg(CAST(substring(listed.key FROM '^s([0-9]+)$') AS int) ORDER BY listed.position)
                    FROM jsonb_array_elements_text({$selection} -> 'subtitles') WITH ORDINALITY AS listed (key, position)
                    WHERE listed.key ~ '^s[0-9]+$'
                ), '[]'::jsonb),
                'burnInSubtitleStream', CAST(substring({$selection} ->> 'burnInSubtitle' FROM '^s([0-9]+)$') AS int)
            )
            SQL;
    }
}
