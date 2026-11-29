<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261129173100 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add account-owned output assignments with owner-consistent device and profile references.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("SET LOCAL lock_timeout = '2s'");
        $this->addSql('ALTER TABLE devices ADD CONSTRAINT uniq_devices_public_id_user_id UNIQUE (public_id, user_id)');
        $this->addSql('ALTER TABLE eq_device_profiles ADD CONSTRAINT uniq_eq_device_profiles_public_id_user_id UNIQUE (public_id, user_id)');
        $this->addSql(<<<'SQL'
            CREATE TABLE eq_output_assignments (
                id UUID NOT NULL PRIMARY KEY,
                public_id TEXT NOT NULL,
                user_id UUID NOT NULL,
                device_public_id TEXT NOT NULL,
                output_key TEXT NOT NULL,
                label TEXT NOT NULL,
                profile_public_id TEXT NOT NULL,
                created_at TIMESTAMP WITH TIME ZONE NOT NULL,
                updated_at TIMESTAMP WITH TIME ZONE NOT NULL,
                CONSTRAINT uniq_eq_output_assignments_public_id UNIQUE (public_id),
                CONSTRAINT uniq_eq_output_assignments_user_id_device_public_id_output_key UNIQUE (user_id, device_public_id, output_key),
                CONSTRAINT uniq_eq_output_assignments_user_id_device_public_id_label UNIQUE (user_id, device_public_id, label),
                CONSTRAINT chk_eq_output_assignments_output_key CHECK (length(output_key) BETWEEN 1 AND 255 AND btrim(output_key) <> ''),
                CONSTRAINT chk_eq_output_assignments_label CHECK (length(label) BETWEEN 1 AND 255 AND btrim(label) <> ''),
                CONSTRAINT fk_eq_output_assignments_user_id FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
                CONSTRAINT fk_eq_output_assignments_device_public_id_user_id FOREIGN KEY (device_public_id, user_id) REFERENCES devices (public_id, user_id) ON DELETE CASCADE,
                CONSTRAINT fk_eq_output_assignments_profile_public_id_user_id FOREIGN KEY (profile_public_id, user_id) REFERENCES eq_device_profiles (public_id, user_id) ON DELETE CASCADE
            )
            SQL);
        $this->addSql('CREATE INDEX idx_eq_output_assignments_device_public_id_user_id ON eq_output_assignments (device_public_id, user_id)');
        $this->addSql('CREATE INDEX idx_eq_output_assignments_profile_public_id_user_id ON eq_output_assignments (profile_public_id, user_id)');
        foreach ([
            'insert' => 'NEW TABLE AS query_new_rows',
            'update' => 'OLD TABLE AS query_old_rows NEW TABLE AS query_new_rows',
            'delete' => 'OLD TABLE AS query_old_rows',
        ] as $operation => $transition) {
            $event = strtoupper($operation);
            $this->addSql("CREATE TRIGGER query_capture_{$operation} AFTER {$event} ON eq_output_assignments REFERENCING {$transition} FOR EACH STATEMENT EXECUTE FUNCTION query_live_capture_users_statement('{id,public_id,user_id,device_public_id,output_key,label,profile_public_id,created_at,updated_at}', '{preferences}', '{user}')");
        }
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Removing output assignments would discard saved device settings.');
    }
}
