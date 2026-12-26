<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Deleting a library deletes its file rows by foreign key, and each of them looked for the seasons to
 * analyse again in the library that was already gone. The two triggers now leave such rows alone.
 */
final class Version20261226030000 extends AbstractMigration
{
    private const array FUNCTIONS = [
        'intro_analysis_dirty' => 'catalog_dirty_intro_seasons',
        'outro_analysis_dirty' => 'catalog_dirty_outro_seasons',
    ];

    public function getDescription(): string
    {
        return 'Mark no seasons for analysis when their library is deleted';
    }

    public function up(Schema $schema): void
    {
        foreach (self::FUNCTIONS as $trigger => $function) {
            // A foreign key's trigger runs the statement that deletes the row.
            $this->addSql("CREATE OR REPLACE TRIGGER {$trigger} AFTER INSERT OR DELETE OR UPDATE ON library_file_index FOR EACH ROW WHEN (pg_trigger_depth() = 0) EXECUTE FUNCTION {$function}()");
        }
    }

    public function down(Schema $schema): void
    {
        foreach (self::FUNCTIONS as $trigger => $function) {
            $this->addSql("CREATE OR REPLACE TRIGGER {$trigger} AFTER INSERT OR DELETE OR UPDATE ON library_file_index FOR EACH ROW EXECUTE FUNCTION {$function}()");
        }
    }
}
