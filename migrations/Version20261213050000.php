<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261213050000 extends AbstractMigration
{
    private const string HEALTHS = "'in_sync', 'catching_up', 'buffering'";

    public function getDescription(): string
    {
        return 'Accept the sync health no_stream, which a member\'s player reports when the server refuses to start its stream.';
    }

    public function up(Schema $schema): void
    {
        // Replacing the check takes ACCESS EXCLUSIVE on party_participants, which every party turn
        // reads, and scans it once; the new list holds every value of the old one, so every stored
        // row passes.
        $this->addSql("SET LOCAL lock_timeout = '2s'");
        $this->addSql($this->replaceCheck(self::HEALTHS . ", 'no_stream'"));
    }

    public function down(Schema $schema): void
    {
        // A stored no_stream becomes no report yet, not buffering, which would hold the party for
        // a player that cannot catch up. The player's next report records its health again.
        $this->addSql("SET LOCAL lock_timeout = '2s'");
        $this->addSql("UPDATE party_participants SET sync_health = NULL WHERE sync_health = 'no_stream'");
        $this->addSql($this->replaceCheck(self::HEALTHS));
    }

    private function replaceCheck(string $healths): string
    {
        return <<<SQL
            ALTER TABLE party_participants
                DROP CONSTRAINT chk_party_participants_sync_health,
                ADD CONSTRAINT chk_party_participants_sync_health CHECK (sync_health IN ({$healths}))
            SQL;
    }
}
