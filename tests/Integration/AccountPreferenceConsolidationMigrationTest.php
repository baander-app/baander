<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\UserPreference\Application\Settings\VersionedPreference;
use App\UserPreference\Infrastructure\Doctrine\UserSettingRepository;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Tools\DsnParser;
use Doctrine\Migrations\AbstractMigration;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class AccountPreferenceConsolidationMigrationTest extends TestCase
{
    private Connection $connection;
    private string $schema;

    protected function setUp(): void
    {
        $url = getenv('OUTBOX_TEST_DATABASE_URL');
        if (!$url) {
            self::markTestSkipped('Requires disposable PostgreSQL with the application extensions.');
        }
        $this->connection = DriverManager::getConnection((new DsnParser(['postgresql' => 'pdo_pgsql']))->parse($url));
        $this->schema = 'account_preference_upgrade_' . bin2hex(random_bytes(8));
        $this->connection->executeStatement('CREATE SCHEMA ' . $this->schema);
        $this->connection->executeStatement('SET search_path TO ' . $this->schema . ', public');
        $files = glob(dirname(__DIR__, 2) . '/migrations/Version*.php') ?: [];
        sort($files, SORT_STRING);
        foreach ($files as $file) {
            if (basename($file, '.php') < 'Version20261129221500') {
                $this->migrate($file);
            }
        }
    }

    protected function tearDown(): void
    {
        if (isset($this->connection)) {
            while ($this->connection->isTransactionActive()) {
                $this->connection->rollBack();
            }
            $this->connection->executeStatement('DROP SCHEMA ' . $this->schema . ' CASCADE');
            $this->connection->close();
        }
    }

    public function testUpgradePreservesChoicesRevisionsHistoryAndCaptureBoundary(): void
    {
        $user = $this->seedPreferences();
        $historyBefore = $this->connection->fetchAllAssociative('SELECT * FROM preference_history ORDER BY preference_type, version');
        $inboxBefore = (int) $this->connection->fetchOne('SELECT count(*) FROM query_change_inbox');
        $this->migrate(dirname(__DIR__, 2) . '/migrations/Version20261129221500.php');
        $store = new UserSettingRepository($this->connection);
        self::assertSame('dark', $store->find($user, 'preferences.theme_mood'));
        self::assertSame('custom-accent', $store->find($user, 'preferences.accent_color'));
        self::assertSame('da', $store->find($user, 'language'));
        foreach (VersionedPreference::cases() as $preference) {
            self::assertSame(
                ['payload' => $preference === VersionedPreference::Layout ? [] : ['saved' => $preference->value], 'version' => 4],
                $store->findVersioned($user, $preference),
            );
        }
        self::assertSame($historyBefore, $this->connection->fetchAllAssociative('SELECT * FROM preference_history ORDER BY preference_type, version'));
        self::assertSame($inboxBefore, (int) $this->connection->fetchOne('SELECT count(*) FROM query_change_inbox'));
        self::assertSame(5, (int) $this->connection->fetchOne(
            "SELECT count(*) FROM user_settings WHERE user_id = :user AND updated_at = TIMESTAMPTZ '2026-11-20 12:34:56.654321+00'",
            ['user' => $user->toString()],
        ));
        foreach (['user_theme_moods', 'user_accent_colors', 'audio_preferences', 'player_preferences', 'layout_preferences'] as $table) {
            self::assertFalse($this->connection->fetchOne(
                'SELECT EXISTS (SELECT 1 FROM information_schema.tables WHERE table_schema = current_schema() AND table_name = :table)',
                ['table' => $table],
            ));
        }

        self::assertSame(5, $store->saveVersioned($user, VersionedPreference::Audio, ['saved' => 'audio'], 4));
        self::assertGreaterThan($inboxBefore, (int) $this->connection->fetchOne('SELECT count(*) FROM query_change_inbox'));
        $historical = $this->connection->fetchOne(
            "SELECT payload FROM preference_history WHERE user_id = :user AND preference_type = 'audio' AND version = 2",
            ['user' => $user->toString()],
        );
        $payload = json_decode($historical, true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(6, $store->saveVersioned($user, VersionedPreference::Audio, $payload, 5));
        self::assertSame(['payload' => ['historical' => true], 'version' => 6], $store->findVersioned($user, VersionedPreference::Audio));
        $this->connection->executeStatement('DELETE FROM users WHERE id = :user', ['user' => $user->toString()]);
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT count(*) FROM user_settings'));
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT count(*) FROM preference_history'));
    }

    public function testCollidingKeyAbortsTheWholeUpgrade(): void
    {
        $user = $this->seedPreferences();
        $this->connection->insert('user_settings', [
            'user_id' => $user->toString(),
            'key' => 'preferences.theme_mood',
            'value' => '"warm"',
        ]);
        try {
            $this->migrate(dirname(__DIR__, 2) . '/migrations/Version20261129221500.php');
            self::fail('A collision must abort migration rather than replace an existing choice.');
        } catch (UniqueConstraintViolationException) {
            self::assertSame('dark', $this->connection->fetchOne('SELECT theme_mood FROM user_theme_moods'));
            self::assertSame('"warm"', $this->connection->fetchOne("SELECT value FROM user_settings WHERE key = 'preferences.theme_mood'"));
            self::assertFalse($this->connection->fetchOne(
                "SELECT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = current_schema() AND table_name = 'user_settings' AND column_name = 'version')",
            ));
            self::assertSame(3, (int) $this->connection->fetchOne(
                "SELECT count(*) FROM pg_trigger WHERE tgrelid = 'user_settings'::regclass AND tgname LIKE 'query_capture_%'",
            ));
        }
    }

    private function seedPreferences(): Uuid
    {
        $user = Uuid::generate();
        $this->connection->executeStatement(
            "INSERT INTO users (id, public_id, name, email, password, created_at, updated_at) VALUES (:id, :public_id, 'Preference owner', :email, 'unused', now(), now())",
            ['id' => $user->toString(), 'public_id' => (new PublicId())->toString(), 'email' => $user->toString() . '@baander.app'],
        );
        foreach (['user_theme_moods' => ['theme_mood', 'dark'], 'user_accent_colors' => ['accent_color', 'custom-accent']] as $table => [$column, $value]) {
            $this->connection->executeStatement(
                "INSERT INTO {$table} (id, user_id, {$column}, created_at, updated_at) VALUES (:id, :user, :value, now(), TIMESTAMPTZ '2026-11-20 12:34:56.654321+00')",
                ['id' => Uuid::generate()->toString(), 'user' => $user->toString(), 'value' => $value],
            );
        }
        foreach (VersionedPreference::cases() as $preference) {
            $this->connection->executeStatement(
                "INSERT INTO {$preference->value}_preferences (id, user_id, payload, version, created_at, updated_at) VALUES (:id, :user, CAST(:payload AS jsonb), 4, now(), TIMESTAMPTZ '2026-11-20 12:34:56.654321+00')",
                ['id' => Uuid::generate()->toString(), 'user' => $user->toString(), 'payload' => json_encode($preference === VersionedPreference::Layout ? [] : ['saved' => $preference->value], JSON_THROW_ON_ERROR)],
            );
            foreach ([2, 4] as $version) {
                $this->connection->executeStatement(
                    "INSERT INTO preference_history (id, user_id, preference_type, version, payload, created_at) VALUES (:id, :user, :type, :version, '{\"historical\":true}', now())",
                    ['id' => Uuid::generate()->toString(), 'user' => $user->toString(), 'type' => $preference->value, 'version' => $version],
                );
            }
        }
        $this->connection->insert('user_settings', ['user_id' => $user->toString(), 'key' => 'language', 'value' => '"da"']);

        return $user;
    }

    private function migrate(string $file): void
    {
        require_once $file;
        $class = 'DoctrineMigrations\\' . basename($file, '.php');
        $migration = new $class($this->connection, new NullLogger());
        self::assertInstanceOf(AbstractMigration::class, $migration);
        $migration->up(new Schema());
        $this->connection->transactional(function () use ($migration): void {
            foreach ($migration->getSql() as $query) {
                $statement = $query->getStatement();
                if (preg_match('/\A\s*CREATE EXTENSION\b/i', $statement) === 1) {
                    continue;
                }
                $this->connection->executeStatement($statement, $query->getParameters(), $query->getTypes());
            }
        });
    }
}
