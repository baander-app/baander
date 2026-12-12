<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261212200000 extends AbstractMigration
{
    public const string EXPIRY_JOB_ID = '01a26b47-f78b-7f57-b360-5b8b5a6a64e9';
    public const string EXPIRY_COMMAND = 'App\\Auth\\Application\\Command\\User\\DisableExpiredGuestAccountsCommand';
    public const string EXPIRY_EXPRESSION = '* * * * *';

    private const string USER_COLUMNS = '{id,public_id,name,email,email_verified_at,pending_email,created_at,roles,disabled,guest,guest_expires_at}';
    private const string PREVIOUS_USER_COLUMNS = '{id,public_id,name,email,email_verified_at,pending_email,created_at,roles,disabled}';

    public function getDescription(): string
    {
        return 'Guest accounts: users without an email address or password, with an expiry, set up through a single-use link; disable expired guests every minute.';
    }

    public function up(Schema $schema): void
    {
        // Dropping NOT NULL and adding a column with a constant default rewrite nothing, but they
        // and the trigger replacement need ACCESS EXCLUSIVE on users, which every request reads.
        $this->addSql("SET LOCAL lock_timeout = '2s'");
        // A guest account has no address until the guest confirms one, and no password when it
        // signs in with a passkey. uniq_users_email treats NULLs as distinct, so any number of
        // guests can be without an address.
        $this->addSql('ALTER TABLE users ALTER email DROP NOT NULL, ALTER password DROP NOT NULL');
        $this->addSql('ALTER TABLE users ADD guest BOOLEAN DEFAULT false NOT NULL, ADD guest_expires_at TIMESTAMP WITH TIME ZONE DEFAULT NULL');

        // The account settings and the admin user list show guest status and expiry, so a change
        // to either is an account change. Only the relevant column list the triggers pass changes.
        $this->replaceUserCaptureTriggers(self::USER_COLUMNS);

        // One outstanding token per guest, its SHA-256 hash only. A used token keeps its row, so
        // its link can say that it was used, until a new link replaces the row.
        $this->addSql(<<<'SQL'
            CREATE TABLE guest_setup_tokens (
                user_id UUID NOT NULL,
                token_hash TEXT NOT NULL,
                created_at TIMESTAMP WITH TIME ZONE NOT NULL,
                expires_at TIMESTAMP WITH TIME ZONE NOT NULL,
                used_at TIMESTAMP WITH TIME ZONE DEFAULT NULL,
                CONSTRAINT guest_setup_tokens_pkey PRIMARY KEY (user_id)
            )
            SQL);
        $this->addSql('CREATE UNIQUE INDEX uniq_guest_setup_tokens_token_hash ON guest_setup_tokens (token_hash)');
        $this->addSql('ALTER TABLE guest_setup_tokens ADD CONSTRAINT fk_guest_setup_tokens_user_id FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE');

        // The schedule is installed data, so its seed publishes no administrator change.
        $this->addSql('ALTER TABLE scheduled_jobs DISABLE TRIGGER query_capture_insert');
        $this->addSql(
            <<<'SQL'
                WITH sampled_clock AS MATERIALIZED (SELECT clock_timestamp() AS now)
                INSERT INTO scheduled_jobs (
                    id, public_id, revision, name, expression, job_type, command, status,
                    description, parameters, created_at, updated_at, next_run_at, recovery_after, run_count
                )
                SELECT CAST(:id AS uuid), translate(substr(encode(gen_random_bytes(16), 'base64'), 1, 21), '+/', '-_'),
                    gen_random_uuid(), :name, :expression, 'messenger', :command, 'active',
                    :description, CAST('[]' AS json), now, now,
                    date_bin(INTERVAL '1 minute', now, TIMESTAMPTZ '2000-01-01 00:00:00+00') + INTERVAL '1 minute',
                    now, 0
                FROM sampled_clock
                SQL,
            [
                'id' => self::EXPIRY_JOB_ID,
                'name' => 'Disable expired guest accounts',
                'expression' => self::EXPIRY_EXPRESSION,
                'command' => self::EXPIRY_COMMAND,
                'description' => 'Disables the guest accounts whose expiry has passed, ending their sessions.',
            ],
        );
        $this->addSql('ALTER TABLE scheduled_jobs ENABLE TRIGGER query_capture_insert');
    }

    public function down(Schema $schema): void
    {
        $this->abortIf(
            (bool) $this->connection->fetchOne('SELECT EXISTS (SELECT 1 FROM users WHERE email IS NULL OR password IS NULL)'),
            'Some accounts have no email address or no password, which the earlier schema requires. Delete the guest accounts first (app:user:delete).',
        );

        $this->addSql("SET LOCAL lock_timeout = '2s'");
        $this->addSql('DELETE FROM scheduled_jobs WHERE id = :id', ['id' => self::EXPIRY_JOB_ID]);
        $this->addSql('DROP TABLE guest_setup_tokens');
        $this->replaceUserCaptureTriggers(self::PREVIOUS_USER_COLUMNS);
        $this->addSql('ALTER TABLE users DROP guest, DROP guest_expires_at');
        $this->addSql('ALTER TABLE users ALTER email SET NOT NULL, ALTER password SET NOT NULL');
    }

    private function replaceUserCaptureTriggers(string $columns): void
    {
        $this->addSql('DROP TRIGGER query_capture_before ON users');
        $this->addSql('DROP TRIGGER query_capture_insert ON users');
        $this->addSql(sprintf(
            "CREATE TRIGGER query_capture_before BEFORE UPDATE OR DELETE ON users FOR EACH ROW EXECUTE FUNCTION query_live_capture_row('%s', '{account,admin-users,activity}', '{self,admin}')",
            $columns,
        ));
        $this->addSql(sprintf(
            "CREATE TRIGGER query_capture_insert AFTER INSERT ON users FOR EACH ROW EXECUTE FUNCTION query_live_capture_row('%s', '{account,admin-users,activity}', '{self,admin}')",
            $columns,
        ));
    }
}
