<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261130175000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Keep known movie release dates for franchise ordering.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE movies ADD release_date DATE DEFAULT NULL');
        $this->replaceCaptureColumns(true);
    }

    public function down(Schema $schema): void
    {
        $this->replaceCaptureColumns(false);
        $this->addSql('ALTER TABLE movies DROP release_date');
    }

    private function replaceCaptureColumns(bool $withReleaseDate): void
    {
        $columns = 'id,public_id,library_id,title,year,summary,tmdb_id,imdb_id,overview,tagline,poster_url,backdrop_url,runtime,rating,original_language,tmdb_collection_id,collection_name,locked_fields,created_at,matched_provider,provider_id,external_ids,hand_matched';
        if ($withReleaseDate) {
            $columns .= ',release_date';
        }
        $this->addSql('DROP TRIGGER query_capture_before ON movies');
        $this->addSql('DROP TRIGGER query_capture_insert ON movies');
        $this->addSql("CREATE TRIGGER query_capture_before BEFORE UPDATE OR DELETE ON movies FOR EACH ROW EXECUTE FUNCTION query_live_capture_row('{{$columns}}', '{catalog,libraries,activity,recommendations,admin-media,admin-metadata}', '{library}')");
        $this->addSql("CREATE TRIGGER query_capture_insert AFTER INSERT ON movies FOR EACH ROW EXECUTE FUNCTION query_live_capture_row('{{$columns}}', '{catalog,libraries,activity,recommendations,admin-media,admin-metadata}', '{library}')");
    }
}
