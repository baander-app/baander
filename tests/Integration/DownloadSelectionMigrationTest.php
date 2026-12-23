<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Download\Domain\Model\DownloadSelection;
use App\Download\Domain\Model\EstimateRequest;
use App\Shared\Domain\Model\PublicId;
use App\Tests\Support\FinalSchemaBootstrap;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Tools\DsnParser;
use DoctrineMigrations\Version20261223170000;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

require_once dirname(__DIR__, 2) . '/migrations/Version20261223170000.php';

/** Stored selections and estimate requests of downloads that exist read back after the rename, and after its reversal. */
final class DownloadSelectionMigrationTest extends TestCase
{
    private const string USER = '0199bf3c-8a00-7000-8000-c4a1d0000002';
    private const string VIDEO = '0199bf3c-8a00-7000-8000-c4a1d0000003';
    private const string DEVICE = 'selection00000device1';

    private const array CONVERTED = [
        'original' => false, 'resolution' => '720p', 'videoCodec' => 'h264', 'rateMode' => 'quality', 'rateValue' => 3,
        'audioStreams' => [1, 2], 'subtitleStreams' => [4, 3], 'burnInSubtitleStream' => 5, 'keepHdr' => false,
    ];

    private const array WITHOUT_SUBTITLES = [...self::CONVERTED, 'subtitleStreams' => [], 'burnInSubtitleStream' => null];

    private const array ORIGINAL = [
        'original' => true, 'resolution' => null, 'videoCodec' => null, 'rateMode' => null, 'rateValue' => null,
        'audioStreams' => [], 'subtitleStreams' => [], 'burnInSubtitleStream' => null, 'keepHdr' => false,
    ];

    private Connection $connection;
    private string $schema;

    protected function setUp(): void
    {
        $url = getenv('OUTBOX_TEST_DATABASE_URL');
        if (!is_string($url) || $url === '') {
            self::markTestSkipped('Set OUTBOX_TEST_DATABASE_URL to a disposable PostgreSQL database.');
        }
        $this->schema = 'download_selection_' . (random_bytes(8) |> bin2hex(...));
        $this->connection = DriverManager::getConnection(new DsnParser(['postgresql' => 'pdo_pgsql'])->parse($url));
        $this->connection->executeStatement('CREATE SCHEMA ' . $this->schema);
        $this->connection->executeStatement('SET search_path TO ' . $this->schema . ', public');
        FinalSchemaBootstrap::bootstrap($this->connection);
        $this->migrate('down');
        $this->connection->executeStatement(
            "INSERT INTO users (id, public_id, name, email, password, created_at, updated_at) VALUES (?, 'selection000000owner1', 'Owner', 'owner@baander.app', 'hash', now(), now())",
            [self::USER],
        );
        $this->connection->executeStatement(
            "INSERT INTO devices (id, public_id, user_id, device_id, created_at) VALUES (gen_random_uuid(), ?, ?, gen_random_uuid(), now())",
            [self::DEVICE, self::USER],
        );
        $this->connection->executeStatement(
            "INSERT INTO videos (id, public_id, path, hash, created_at, updated_at) VALUES (?, 'selection000000video1', '/library/film.mkv', 'hash', now(), now())",
            [self::VIDEO],
        );
    }

    protected function tearDown(): void
    {
        if (isset($this->connection)) {
            $this->connection->executeStatement('DROP SCHEMA IF EXISTS ' . $this->schema . ' CASCADE');
            $this->connection->close();
        }
    }

    public function testStoredSelectionsNameTheirSubtitlesByKeyAfterwardsWithoutAnnouncingARowToMembers(): void
    {
        $converted = $this->download(self::CONVERTED);
        $plain = $this->download(self::WITHOUT_SUBTITLES);
        $original = $this->download(self::ORIGINAL);
        $estimate = $this->estimate(self::CONVERTED);
        $announced = $this->revisions();

        $this->migrate('up');

        $selection = DownloadSelection::fromArray($this->selection($converted));
        self::assertSame([[1, 2], [], ['s4', 's3'], 's5'], [$selection->audioStreams, $selection->copiedAudioStreams, $selection->subtitles, $selection->burnInSubtitle]);
        self::assertSame(['720p', 'h264', 3], [$selection->resolution, $selection->videoCodec, $selection->rateValue]);
        self::assertEqualsCanonicalizing(array_keys($selection->toArray()), array_keys($this->selection($converted)), 'No earlier field is left behind.');
        $without = DownloadSelection::fromArray($this->selection($plain));
        self::assertSame([[], null], [$without->subtitles, $without->burnInSubtitle]);
        self::assertEquals(DownloadSelection::original(), DownloadSelection::fromArray($this->selection($original)));
        self::assertEquals($selection, EstimateRequest::fromArray($this->request($estimate))->selection);
        self::assertSame($announced, $this->revisions());
    }

    public function testTheReversalRestoresTheStreamIndexesAndLeavesOutAFileBesideTheVideo(): void
    {
        $download = $this->download(self::CONVERTED);
        $plain = $this->download(self::WITHOUT_SUBTITLES);
        $estimate = $this->estimate(self::CONVERTED);
        $this->migrate('up');
        $beside = $this->selection($download);
        $this->connection->executeStatement(
            'UPDATE offline_downloads SET selection = ? WHERE public_id = ?',
            [json_encode(['subtitles' => ['s4', 'x9f', 's3']] + $beside, JSON_THROW_ON_ERROR), $download],
        );

        $this->migrate('down');

        self::assertEqualsCanonicalizing(self::CONVERTED, $this->selection($download));
        self::assertSame([4, 3], $this->selection($download)['subtitleStreams']);
        self::assertEqualsCanonicalizing(self::WITHOUT_SUBTITLES, $this->selection($plain));
        self::assertEqualsCanonicalizing(self::CONVERTED, $this->request($estimate)['selection']);
    }

    /** @param array<string, mixed> $selection */
    private function download(array $selection): string
    {
        $publicId = new PublicId()->toString();
        $this->connection->executeStatement(
            'INSERT INTO offline_downloads (id, public_id, user_id, device_public_id, video_id, state, progress_percent, selection, source_pin, request_id, generation, transfer_generation, reserved_bytes, queued_at, created_at, updated_at)'
            . " VALUES (gen_random_uuid(), ?, ?, ?, ?, 'queued', 0, ?, '{}', ?, 0, 0, 0, now(), now(), now())",
            [$publicId, self::USER, self::DEVICE, self::VIDEO, json_encode($selection, JSON_THROW_ON_ERROR), 'request-' . $publicId],
        );

        return $publicId;
    }

    /** @param array<string, mixed> $selection */
    private function estimate(array $selection): string
    {
        $publicId = new PublicId()->toString();
        $request = ['source' => ['contentHash' => 'hash', 'sizeBytes' => 4096, 'modifiedAt' => 1_765_000_000], 'selection' => $selection, 'model' => 'vmaf'];
        $this->connection->executeStatement(
            'INSERT INTO download_estimates (id, public_id, user_id, video_id, sample_key, cache_key, request, state, progress_percent, generation, created_at, updated_at)'
            . " VALUES (gen_random_uuid(), ?, ?, ?, 'sample', ?, ?, 'queued', 0, 0, now(), now())",
            [$publicId, self::USER, self::VIDEO, $publicId, json_encode($request, JSON_THROW_ON_ERROR)],
        );

        return $publicId;
    }

    /** @return array<string, mixed> */
    private function selection(string $download): array
    {
        return json_decode((string) $this->connection->fetchOne('SELECT selection FROM offline_downloads WHERE public_id = ?', [$download]), true, flags: JSON_THROW_ON_ERROR);
    }

    /** @return array<string, mixed> */
    private function request(string $estimate): array
    {
        return json_decode((string) $this->connection->fetchOne('SELECT request FROM download_estimates WHERE public_id = ?', [$estimate]), true, flags: JSON_THROW_ON_ERROR);
    }

    /** @return list<array<string, mixed>> the revisions live updates announce, per family and scope */
    private function revisions(): array
    {
        return $this->connection->fetchAllAssociative('SELECT family, scope_kind, scope_id, revision FROM query_scope_revision ORDER BY family, scope_kind, scope_id');
    }

    private function migrate(string $direction): void
    {
        $migration = new Version20261223170000($this->connection, new NullLogger());
        $migration->{$direction}(new Schema());
        $this->connection->transactional(static function (Connection $connection) use ($migration): void {
            foreach ($migration->getSql() as $query) {
                $connection->executeStatement($query->getStatement(), $query->getParameters(), $query->getTypes());
            }
        });
    }
}
