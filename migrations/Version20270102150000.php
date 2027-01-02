<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20270102150000 extends AbstractMigration
{
    private const string CAPTURED = 'id,public_id,library_id,title_key,title,title_locked,created_at,right_to_left,direction_locked';

    private const string ADDED = ',language,language_locked';

    private const string JOB_COMMAND = 'App\\Reading\\Application\\Command\\RecognizePagesCommand';

    private const string JOB_BEFORE = 'Reads the words of magazine pages that have no text while the reading.recognize_text setting is on.';

    private const string JOB_AFTER = 'Reads the words of magazine pages that have no text while the reading.recognize_text setting is on, and finds the languages of titles.';

    public function getDescription(): string
    {
        return 'Keep the languages of titles, which of them somebody has set, and which words have been counted';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            ALTER TABLE publications
                ADD COLUMN language text DEFAULT NULL,
                ADD COLUMN language_locked boolean DEFAULT FALSE NOT NULL,
                ADD COLUMN language_read_at timestamptz DEFAULT NULL,
                ADD CONSTRAINT chk_publications_language CHECK (language ~ '^[a-z]{2}$'),
                ADD CONSTRAINT chk_publications_language_locked CHECK (NOT language_locked OR language IS NOT NULL)
            SQL);
        $this->capture(self::CAPTURED . self::ADDED);
        $this->describeJob(self::JOB_BEFORE, self::JOB_AFTER);
    }

    public function down(Schema $schema): void
    {
        $this->describeJob(self::JOB_AFTER, self::JOB_BEFORE);
        $this->capture(self::CAPTURED);
        $this->addSql('ALTER TABLE publications DROP COLUMN language_read_at, DROP COLUMN language_locked, DROP COLUMN language');
    }

    /** The trigger of deletions stays: it reads the library of the deleted rows, and no other column. */
    private function capture(string $columns): void
    {
        foreach ([
            'insert' => 'AFTER INSERT ON publications FOR EACH ROW',
            'update' => 'BEFORE UPDATE ON publications FOR EACH ROW',
        ] as $event => $when) {
            $this->addSql("DROP TRIGGER query_capture_{$event} ON publications");
            $this->addSql("CREATE TRIGGER query_capture_{$event} {$when} EXECUTE FUNCTION query_live_capture_row('{{$columns}}', '{catalog}', '{library}')");
        }
    }

    /** A description that an administrator wrote stays. */
    private function describeJob(string $from, string $to): void
    {
        $this->addSql(
            'UPDATE scheduled_jobs SET description = :to WHERE command = :command AND description = :from',
            ['to' => $to, 'command' => self::JOB_COMMAND, 'from' => $from],
        );
    }
}
