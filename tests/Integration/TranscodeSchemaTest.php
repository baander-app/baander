<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Tests\Support\FixtureTables;
use App\Transcode\Domain\ValueObject\AacImplementation;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Tools\DsnParser;
use PHPUnit\Framework\TestCase;

/** The defaults, identities and checks of transcode jobs and audio renditions. */
final class TranscodeSchemaTest extends TestCase
{
    private const array COPY = ['mode' => 'copy', 'bitrate' => null, 'stream_index' => 2, 'output_container' => 'mp4', 'source_hash' => '1234567890abcdef'];

    private Connection $connection;
    private string $schema;
    private string $user;
    private string $video;

    protected function setUp(): void
    {
        $url = getenv('OUTBOX_TEST_DATABASE_URL');
        if (!$url) {
            self::markTestSkipped('Requires migrated disposable PostgreSQL.');
        }
        $this->connection = DriverManager::getConnection(new DsnParser(['postgresql' => 'pdo_pgsql'])->parse($url));
        $this->schema = 'transcode_schema_' . (random_bytes(8) |> bin2hex(...));
        $this->connection->executeStatement('CREATE SCHEMA ' . $this->schema);
        $this->connection->executeStatement('SET search_path TO ' . $this->schema . ', public');
        FixtureTables::copy($this->connection, ['users', 'videos', 'transcode_jobs', 'audio_rendition_runtime']);
        $this->user = Uuid::generate()->toString();
        $this->video = Uuid::generate()->toString();
        $this->connection->executeStatement(
            "INSERT INTO users (id, public_id, name, email, password, created_at, updated_at) VALUES (?, ?, 'Listener', 'listener@baander.app', 'hash', now(), now())",
            [$this->user, new PublicId()->toString()],
        );
        $this->connection->executeStatement(
            "INSERT INTO videos (id, public_id, path, hash, created_at, updated_at) VALUES (?, ?, '/fixture/video.mp4', 'fixture', now(), now())",
            [$this->video, new PublicId()->toString()],
        );
    }

    protected function tearDown(): void
    {
        if (isset($this->connection)) {
            $this->connection->executeStatement('DROP SCHEMA ' . $this->schema . ' CASCADE');
            $this->connection->close();
        }
    }

    public function testAJobHasNoPresentationByDefaultAndMustNameItsRequest(): void
    {
        $job = $this->job(['request_id' => 'client']);

        self::assertSame(
            ['presentation_selection' => null, 'presentation_key' => 'legacy', 'request_id' => 'client'],
            $this->connection->fetchAssociative('SELECT presentation_selection, presentation_key, request_id FROM transcode_jobs WHERE id = ?', [$job]),
        );
        $this->assertRefused('23502', 'request_id', fn (): string => $this->job([]));
    }

    public function testEachRequestForACopyPresentationHasItsOwnJob(): void
    {
        $this->job(['request_id' => 'client']);
        $this->job(['request_id' => 'client', 'presentation_key' => 'source-proof']);
        $this->job(['request_id' => 'second-client', 'presentation_key' => 'source-proof']);

        self::assertSame(3, (int) $this->connection->fetchOne('SELECT count(*) FROM transcode_jobs'));
        $this->assertRefused(
            '23505',
            'uniq_transcode_jobs_owner_user_id_video_id_quality_tier_name',
            fn (): string => $this->job(['request_id' => 'client', 'presentation_key' => 'source-proof']),
        );
    }

    public function testARenditionEncodesByDefaultAndACopyOfTheSameTrackIsStoredBesideIt(): void
    {
        $this->rendition('encode', ['bitrate' => 128000]);
        $this->rendition('copy', self::COPY);

        self::assertSame(
            [
                ['rendition_key' => 'copy', 'mode' => 'copy', 'bitrate' => null],
                ['rendition_key' => 'encode', 'mode' => 'encode', 'bitrate' => 128000],
            ],
            $this->connection->fetchAllAssociative('SELECT rendition_key, mode, bitrate FROM audio_rendition_runtime ORDER BY rendition_key'),
        );
    }

    public function testACopyDoesNotAcceptAnEncodingBitrate(): void
    {
        $this->assertRefused(
            '23514',
            'chk_audio_rendition_operation',
            fn () => $this->rendition('copy', [...self::COPY, 'bitrate' => 128000]),
        );
    }

    public function testAFailedRenditionRecordsEveryKnownAacImplementation(): void
    {
        foreach (AacImplementation::cases() as $implementation) {
            $this->rendition($implementation->value, ['bitrate' => 128000, 'state' => 'failed', 'failed_aac_implementation' => $implementation->value]);
        }

        self::assertSame(
            ['bac', 'fdk_aac', 'ffmpeg'],
            $this->connection->fetchFirstColumn('SELECT failed_aac_implementation FROM audio_rendition_runtime ORDER BY failed_aac_implementation COLLATE "C"'),
        );
    }

    /** @param array<string, string> $columns */
    private function job(array $columns): string
    {
        $id = Uuid::generate()->toString();
        $this->connection->insert('transcode_jobs', [
            'id' => $id,
            'public_id' => new PublicId()->toString(),
            'owner_user_id' => $this->user,
            'video_id' => $this->video,
            'quality_tier_name' => '720p',
            'created_at' => '2026-11-20 12:00:00+00',
            'updated_at' => '2026-11-20 12:00:00+00',
            ...$columns,
        ]);

        return $id;
    }

    /** @param array<string, int|string|null> $columns */
    private function rendition(string $key, array $columns): void
    {
        $this->connection->insert('audio_rendition_runtime', [
            'rendition_key' => $key,
            'track_key' => 'track',
            'source_signature' => 'signature',
            'source_path' => '/fixture/source.flac',
            'format' => 'aac',
            'output_directory' => '/fixture/derived/track',
            'state' => 'pending',
            'generation' => 0,
            'updated_at' => '2026-11-20 12:00:00+00',
            'requested_at' => '2026-11-20 12:00:00+00',
            ...$columns,
        ]);
    }

    private function assertRefused(string $sqlState, string $name, \Closure $write): void
    {
        try {
            $write();
        } catch (DriverException $refusal) {
            self::assertSame($sqlState, $refusal->getSQLState());
            self::assertStringContainsString('"' . $name . '"', $refusal->getMessage());

            return;
        }
        self::fail('The schema accepted a row that violates ' . $name . '.');
    }
}
