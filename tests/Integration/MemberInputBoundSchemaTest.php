<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Playlist\Interface\Request\CreatePlaylistRequest;
use App\Shared\Infrastructure\Doctrine\MemberInputBoundViolation;
use App\Tests\Support\FixtureTables;
use App\UserPreference\Domain\Model\SidebarSection;
use App\UserPreference\Interface\Request\UpdateEqDeviceProfileRequest;
use App\UserPreference\Interface\Request\UpdateSidebarSectionsRequest;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Tools\DsnParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Validator\Validation;

/**
 * The member input checks on disposable PostgreSQL: they refuse values over a bound, measure
 * jsonb by its text form, and admit the largest values the request validation accepts.
 */
final class MemberInputBoundSchemaTest extends TestCase
{
    private const string USER = '0199bf3c-8a00-7000-8000-c4a1d0000001';

    private Connection $connection;
    private string $schema;

    protected function setUp(): void
    {
        $url = getenv('OUTBOX_TEST_DATABASE_URL');
        if (!is_string($url) || $url === '') {
            self::markTestSkipped('Set OUTBOX_TEST_DATABASE_URL to a migrated disposable PostgreSQL database.');
        }
        $this->schema = 'member_bounds_' . (random_bytes(8) |> bin2hex(...));
        $this->connection = DriverManager::getConnection(new DsnParser(['postgresql' => 'pdo_pgsql'])->parse($url));
        $this->connection->executeStatement('CREATE SCHEMA ' . $this->schema);
        $this->connection->executeStatement('SET search_path TO ' . $this->schema . ', public');
        FixtureTables::copy($this->connection, [
            'users',
            'eq_device_profiles',
            'listening_sessions',
            'media_activities',
            'playlists',
            'push_subscriptions',
            'radio_sessions',
            'user_sidebar_configs',
        ]);
        $this->connection->executeStatement(
            "INSERT INTO users (id, public_id, name, email, password, created_at, updated_at) VALUES (?, 'bounds0000000000owner', 'Owner', 'owner@baander.app', 'hash', now(), now())",
            [self::USER],
        );
    }

    protected function tearDown(): void
    {
        if (isset($this->connection)) {
            $this->connection->executeStatement('DROP SCHEMA IF EXISTS ' . $this->schema . ' CASCADE');
            $this->connection->close();
        }
    }

    public function testEveryBoundIsValidatedAndJsonbIsMeasuredByItsTextForm(): void
    {
        $validated = $this->connection->fetchAllKeyValue(
            "SELECT conname, convalidated FROM pg_constraint WHERE connamespace = 'public'::regnamespace AND conname IN (?) ORDER BY conname",
            [MemberInputBoundViolation::CONSTRAINTS],
            [ArrayParameterType::STRING],
        );
        self::assertSame(array_fill_keys(MemberInputBoundViolation::CONSTRAINTS, true), $validated);

        self::assertSame([
            'chk_eq_device_profiles_payload_size' => 'CHECK ((octet_length((payload)::text) <= 655360))',
            'chk_listening_sessions_queue_size' => 'CHECK ((octet_length((queue)::text) <= 262144))',
            'chk_playlists_smart_rules_size' => 'CHECK ((octet_length((smart_rules)::text) <= 81920))',
            'chk_user_sidebar_configs_sections_size' => 'CHECK ((octet_length((sections)::text) <= 655360))',
        ], $this->connection->fetchAllKeyValue(
            "SELECT conname, pg_get_constraintdef(oid) FROM pg_constraint WHERE connamespace = 'public'::regnamespace AND conname IN (?) AND conname LIKE '%\\_size' ORDER BY conname",
            [MemberInputBoundViolation::CONSTRAINTS],
            [ArrayParameterType::STRING],
        ));
    }

    /** @return iterable<string, array{string, string, list<mixed>}> constraint, statement and its parameters after the user */
    public static function valuesOverTheirBounds(): iterable
    {
        yield 'playlist name' => ['chk_playlists_name_length', "INSERT INTO playlists (id, public_id, user_id, name, created_at, updated_at) VALUES (gen_random_uuid(), 'bounds0000000playlist', ?, ?, now(), now())", [str_repeat('n', 256)]];
        yield 'playlist description' => ['chk_playlists_description_length', "INSERT INTO playlists (id, public_id, user_id, name, description, created_at, updated_at) VALUES (gen_random_uuid(), 'bounds0000000playlist', ?, 'Name', ?, now(), now())", [str_repeat('d', 2001)]];
        yield 'smart rules' => ['chk_playlists_smart_rules_size', "INSERT INTO playlists (id, public_id, user_id, name, smart_rules, created_at, updated_at) VALUES (gen_random_uuid(), 'bounds0000000playlist', ?, 'Name', ?::jsonb, now(), now())", [self::json(['value' => self::incompressible(81920)])]];
        // jsonb stores a control character in one byte and prints it as a six-character escape.
        yield 'smart rules printed over the bound' => ['chk_playlists_smart_rules_size', "INSERT INTO playlists (id, public_id, user_id, name, smart_rules, created_at, updated_at) VALUES (gen_random_uuid(), 'bounds0000000playlist', ?, 'Name', ?::jsonb, now(), now())", [self::json([['field' => 'genre', 'operator' => 'contains', 'value' => str_repeat("\u{1}", 14_000)]])]];
        yield 'activity platform' => ['chk_media_activities_last_platform_length', "INSERT INTO media_activities (id, public_id, user_id, activity_type, last_platform, created_at, updated_at) VALUES (gen_random_uuid(), 'bounds000000activity2', ?, 'song', ?, now(), now())", [str_repeat('p', 65)]];
        yield 'activity player' => ['chk_media_activities_last_player_length', "INSERT INTO media_activities (id, public_id, user_id, activity_type, last_player, created_at, updated_at) VALUES (gen_random_uuid(), 'bounds000000activity3', ?, 'song', ?, now(), now())", [str_repeat('p', 65)]];
        yield 'eq device id' => ['chk_eq_device_profiles_device_id_length', "INSERT INTO eq_device_profiles (id, public_id, user_id, name, device_id) VALUES (gen_random_uuid(), 'bounds00000000000eqp1', ?, 'Name', ?)", [str_repeat('i', 256)]];
        yield 'eq payload' => ['chk_eq_device_profiles_payload_size', "INSERT INTO eq_device_profiles (id, public_id, user_id, name, payload) VALUES (gen_random_uuid(), 'bounds00000000000eqp2', ?, 'Name', ?::jsonb)", [self::json(['bands' => self::incompressible(655360)])]];
        // jsonb stores 5.0e-324 as a numeric of a few bytes and prints all of its 325 decimals.
        yield 'eq payload printed over the bound' => ['chk_eq_device_profiles_payload_size', "INSERT INTO eq_device_profiles (id, public_id, user_id, name, payload) VALUES (gen_random_uuid(), 'bounds00000000000eqp3', ?, 'Name', ?::jsonb)", [self::json(array_fill(0, 2000, 5.0E-324))]];
        yield 'sidebar sections' => ['chk_user_sidebar_configs_sections_size', "INSERT INTO user_sidebar_configs (id, user_id, media_type, sections, created_at, updated_at) VALUES (gen_random_uuid(), ?, 'music', ?::jsonb, now(), now())", [self::json([self::incompressible(655360)])]];
        yield 'radio stream url' => ['chk_radio_sessions_active_stream_url_length', "INSERT INTO radio_sessions (id, user_id, active_stream_url, created_at, updated_at) VALUES (gen_random_uuid(), ?, ?, now(), now())", ['https://radio.baander.app/' . str_repeat('s', 2048)]];
        yield 'session queue' => ['chk_listening_sessions_queue_size', "INSERT INTO listening_sessions (id, public_id, user_id, queue, created_at, updated_at) VALUES (gen_random_uuid(), 'bounds0000000session1', ?, ?::jsonb, now(), now())", [array_fill(0, 12_500, str_repeat('q', 21)) |> self::json(...)]];
        $subscription = "INSERT INTO push_subscriptions (id, user_id, endpoint, public_key, auth_key, content_encoding, user_agent, created_at) VALUES (gen_random_uuid(), ?, ?, ?, ?, 'aes128gcm', ?, now())";
        yield 'push endpoint' => ['chk_push_subscriptions_endpoint_length', $subscription, ['https://push.baander.app/' . str_repeat('e', 2048), 'key', 'auth', 'Firefox']];
        yield 'push public key' => ['chk_push_subscriptions_public_key_length', $subscription, ['https://push.baander.app/key', str_repeat('k', 129), 'auth', 'Firefox']];
        yield 'push auth key' => ['chk_push_subscriptions_auth_key_length', $subscription, ['https://push.baander.app/auth', 'key', str_repeat('a', 65), 'Firefox']];
        yield 'push user agent' => ['chk_push_subscriptions_user_agent_length', $subscription, ['https://push.baander.app/agent', 'key', 'auth', str_repeat('ø', 256)]];
    }

    /** @param list<mixed> $parameters */
    #[DataProvider('valuesOverTheirBounds')]
    public function testAValueOverItsBoundIsRefused(string $constraint, string $sql, array $parameters): void
    {
        try {
            $this->connection->executeStatement($sql, [self::USER, ...$parameters]);
            self::fail('The check must refuse the value.');
        } catch (DriverException $refusal) {
            self::assertSame('23514', $refusal->getSQLState());
            self::assertStringContainsString('"' . $constraint . '"', $refusal->getMessage());
        }
    }

    public function testTheLargestValuesValidationAcceptsAreStored(): void
    {
        $rules = array_fill(0, 50, ['field' => 'date_added', 'operator' => 'is_not_empty', 'value' => str_repeat('😀', 255)]);
        $this->connection->executeStatement(
            "INSERT INTO playlists (id, public_id, user_id, name, description, smart_rules, created_at, updated_at) VALUES (gen_random_uuid(), 'bounds00000000largest', ?, ?, ?, ?::jsonb, now(), now())",
            [self::USER, str_repeat('ø', 255), str_repeat('ø', 2000), self::json($rules)],
        );
        // The densest jsonb that 16384 bytes of compact JSON can encode: one-digit numbers.
        $densest = '[' . str_repeat('0,', 8191) . '0]';
        self::assertSame(16385, strlen($densest));
        $this->connection->executeStatement(
            "INSERT INTO eq_device_profiles (id, public_id, user_id, name, device_id, payload) VALUES (gen_random_uuid(), 'bounds00000000largest', ?, 'Largest', ?, ?::jsonb)",
            [self::USER, str_repeat('ø', 255), $densest],
        );
        $this->connection->executeStatement(
            "INSERT INTO user_sidebar_configs (id, user_id, media_type, sections, created_at, updated_at) VALUES (gen_random_uuid(), ?, 'music', ?::jsonb, now(), now())",
            [self::USER, $densest],
        );
        $this->connection->executeStatement(
            "INSERT INTO listening_sessions (id, public_id, user_id, queue, created_at, updated_at) VALUES (gen_random_uuid(), 'bounds00000000largest', ?, ?::jsonb, now(), now())",
            [self::USER, self::json(array_fill(0, 10_000, 'aB3dE5fG7hJ9kL1mN3pQr'))],
        );

        self::assertSame(1, (int) $this->connection->fetchOne('SELECT count(*) FROM listening_sessions'));
        self::assertSame(10_000, (int) $this->connection->fetchOne('SELECT jsonb_array_length(queue) FROM listening_sessions'));
    }

    public function testTheLongestTextFormsValidationAcceptsAreStored(): void
    {
        $validator = Validation::createValidatorBuilder()->enableAttributeMapping()->getValidator();
        // Control characters print as six-character escapes: 79800 bytes of text.
        $rules = array_fill(0, 50, ['field' => 'date_added', 'operator' => 'is_not_empty', 'value' => str_repeat("\u{1}", 255)]);
        self::assertCount(0, $validator->validate(new CreatePlaylistRequest(name: 'Longest', smartRules: $rules)));
        // 5.0e-324 prints with all of its 325 decimals: 16381 bytes of compact JSON print as 598780.
        $payload = array_fill(0, 1820, 5.0E-324);
        self::assertCount(0, $validator->validate(new UpdateEqDeviceProfileRequest(payload: $payload)));
        $sections = [['items' => [['id' => '', 'type' => 'page_link', 'label' => '', 'icon' => '', 'config' => array_fill(0, 1812, 5.0E-324)]]]];
        self::assertCount(0, $validator->validate(new UpdateSidebarSectionsRequest(sections: $sections)));
        // The sidebar stores the submitted sections as its domain model writes them.
        $stored = array_map(static fn (array $section): array => SidebarSection::fromArray($section)->toArray(), $sections);

        $this->connection->executeStatement(
            "INSERT INTO playlists (id, public_id, user_id, name, smart_rules, created_at, updated_at) VALUES (gen_random_uuid(), 'bounds000000longtext1', ?, 'Longest', ?::jsonb, now(), now())",
            [self::USER, self::json($rules)],
        );
        $this->connection->executeStatement(
            "INSERT INTO eq_device_profiles (id, public_id, user_id, name, payload) VALUES (gen_random_uuid(), 'bounds000000longtext1', ?, 'Longest', ?::jsonb)",
            [self::USER, self::json($payload)],
        );
        $this->connection->executeStatement(
            "INSERT INTO user_sidebar_configs (id, user_id, media_type, sections, created_at, updated_at) VALUES (gen_random_uuid(), ?, 'music', ?::jsonb, now(), now())",
            [self::USER, self::json($stored)],
        );

        self::assertSame(
            [79_800, 598_780],
            [
                (int) $this->connection->fetchOne('SELECT octet_length(smart_rules::text) FROM playlists'),
                (int) $this->connection->fetchOne('SELECT octet_length(payload::text) FROM eq_device_profiles'),
            ],
        );
    }

    private static function incompressible(int $bytes): string
    {
        return random_bytes(intdiv($bytes, 2) + 1) |> bin2hex(...);
    }

    private static function json(mixed $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
