<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Capture changes to a member's offline downloads and measured estimates for the downloads live
 * family, without hinting on lease renewals or other columns a client view does not show.
 */
final class Version20261222100000 extends AbstractMigration
{
    private const string DOWNLOAD_COLUMNS = '{state,stage,reason,progress_percent,file_bytes}';
    private const string ESTIMATE_COLUMNS = '{state,reason,progress_percent}';

    public function getDescription(): string
    {
        return 'Capture offline_downloads and download_estimates row changes for the downloads live family.';
    }

    public function up(Schema $schema): void
    {
        $this->triggers(self::DOWNLOAD_COLUMNS, self::ESTIMATE_COLUMNS);
    }

    public function down(Schema $schema): void
    {
        $this->dropTriggers();
    }

    private function triggers(string $downloads, string $estimates): void
    {
        $this->addSql("CREATE TRIGGER query_capture_before BEFORE UPDATE OR DELETE ON offline_downloads FOR EACH ROW EXECUTE FUNCTION query_live_capture_row('{$downloads}', '{downloads}', '{user}')");
        $this->addSql("CREATE TRIGGER query_capture_insert AFTER INSERT ON offline_downloads FOR EACH ROW EXECUTE FUNCTION query_live_capture_row('{$downloads}', '{downloads}', '{user}')");
        $this->addSql("CREATE TRIGGER query_capture_before BEFORE UPDATE OR DELETE ON download_estimates FOR EACH ROW EXECUTE FUNCTION query_live_capture_row('{$estimates}', '{downloads}', '{user}')");
        $this->addSql("CREATE TRIGGER query_capture_insert AFTER INSERT ON download_estimates FOR EACH ROW EXECUTE FUNCTION query_live_capture_row('{$estimates}', '{downloads}', '{user}')");
    }

    private function dropTriggers(): void
    {
        $this->addSql('DROP TRIGGER query_capture_before ON offline_downloads');
        $this->addSql('DROP TRIGGER query_capture_insert ON offline_downloads');
        $this->addSql('DROP TRIGGER query_capture_before ON download_estimates');
        $this->addSql('DROP TRIGGER query_capture_insert ON download_estimates');
    }
}
