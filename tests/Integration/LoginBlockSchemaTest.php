<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Tests\Support\FixtureTables;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Tools\DsnParser;
use PHPUnit\Framework\TestCase;

/** Login block fields hold honeypot input: each is bounded to 255 characters on every write. */
final class LoginBlockSchemaTest extends TestCase
{
    private const array FIELDS = ['ip_address', 'email', 'field_value', 'user_agent'];

    private Connection $connection;
    private string $schema;

    protected function setUp(): void
    {
        $url = getenv('OUTBOX_TEST_DATABASE_URL');
        if (!$url) {
            self::markTestSkipped('Requires migrated disposable PostgreSQL.');
        }
        $this->connection = DriverManager::getConnection(new DsnParser(['postgresql' => 'pdo_pgsql'])->parse($url));
        $this->schema = 'login_block_schema_' . (random_bytes(8) |> bin2hex(...));
        $this->connection->executeStatement('CREATE SCHEMA ' . $this->schema);
        $this->connection->executeStatement('SET search_path TO ' . $this->schema . ', public');
        FixtureTables::copy($this->connection, ['login_blocks']);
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

    public function testEveryWriteIsCheckedAgainstTheBoundInCharacters(): void
    {
        self::assertSame(
            [
                'chk_login_blocks_email_length' => [true, 'CHECK ((char_length(email) <= 255))'],
                'chk_login_blocks_field_value_length' => [true, 'CHECK ((char_length(field_value) <= 255))'],
                'chk_login_blocks_ip_address_length' => [true, 'CHECK ((char_length(ip_address) <= 255))'],
                'chk_login_blocks_user_agent_length' => [true, 'CHECK ((char_length(user_agent) <= 255))'],
            ],
            $this->checks(),
        );
        // 255 two-byte characters are 510 bytes and within the bound.
        $this->insertBlock('192.0.2.3', 'bot@baander.app', str_repeat('ø', 255), 'curl/8');
        foreach (self::FIELDS as $field) {
            $values = ['192.0.2.4', 'bot@baander.app', 'filled', 'curl/8'];
            $values[array_search($field, self::FIELDS, true)] = str_repeat('x', 256);
            // DBAL raises 23514, check_violation, as a generic DriverException.
            $this->assertRejected('23514', fn () => $this->insertBlock(...$values), $field);
        }
    }

    public function testBlocksAreIndexedByAgeForTheRetentionDelete(): void
    {
        self::assertSame(
            'CREATE INDEX idx_login_blocks_created_at ON public.login_blocks USING btree (created_at)',
            $this->connection->fetchOne(
                "SELECT indexdef FROM pg_indexes WHERE schemaname = 'public' AND indexname = 'idx_login_blocks_created_at'",
            ),
        );
    }

    private function insertBlock(string $ipAddress, string $email, string $fieldValue, string $userAgent): void
    {
        $this->connection->insert('login_blocks', [
            'id' => Uuid::generate()->toString(),
            'public_id' => new PublicId()->toString(),
            'ip_address' => $ipAddress,
            'email' => $email,
            'field_value' => $fieldValue,
            'user_agent' => $userAgent,
            'created_at' => '2026-11-20 12:00:00+00',
        ]);
    }

    /** @return array<string, array{bool, string}> name => whether validated, and its definition */
    private function checks(): array
    {
        $checks = [];
        foreach ($this->connection->fetchAllAssociative(
            "SELECT conname, convalidated, pg_get_constraintdef(oid) AS definition FROM pg_constraint WHERE contype = 'c' AND conrelid = 'public.login_blocks'::regclass ORDER BY conname",
        ) as $row) {
            $checks[$row['conname']] = [(bool) $row['convalidated'], $row['definition']];
        }

        return $checks;
    }

    private function assertRejected(string $sqlState, \Closure $write, string $field): void
    {
        $this->connection->beginTransaction();
        try {
            $write();
            self::fail($field . ' over the bound must be refused with SQLSTATE ' . $sqlState);
        } catch (DriverException $exception) {
            self::assertSame($sqlState, $exception->getSQLState(), $field);
        } finally {
            $this->connection->rollBack();
        }
    }
}
