<?php

declare(strict_types=1);

namespace App\Tests\Integration\Transcode;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Tests\Fixtures\Library\LibraryScanClaimRace;
use App\Tests\Fixtures\Transcode\DiscMenuSessionRace;
use App\Tests\Support\FinalSchemaBootstrap;
use App\Transcode\Infrastructure\Doctrine\DiscMenuSessionStore;
use Doctrine\DBAL\Connection;

/**
 * The migrated schema in a disposable PostgreSQL namespace, written in autocommit, so every
 * statement reads the database clock afresh and a second session sees committed rows.
 */
trait DiscMenuSessionHarness
{
    private Connection $writer;
    private Connection $observer;
    private DiscMenuSessionStore $store;
    private string $schema;

    protected function setUp(): void
    {
        if (!getenv('OUTBOX_TEST_DATABASE_URL')) {
            self::markTestSkipped('Set OUTBOX_TEST_DATABASE_URL to a disposable PostgreSQL database.');
        }
        $this->schema = 'disc_menu_session_' . bin2hex(random_bytes(8));
        $this->observer = LibraryScanClaimRace::connect('public');
        self::assertStringStartsWith('18.', (string) $this->observer->fetchOne('SHOW server_version'));
        $this->observer->executeStatement('CREATE SCHEMA ' . $this->schema);
        $this->observer->executeStatement('SET search_path TO ' . $this->schema . ', public');
        $this->writer = LibraryScanClaimRace::connect($this->schema);
        FinalSchemaBootstrap::bootstrap($this->writer);
        $this->store = DiscMenuSessionRace::store($this->writer);
    }

    protected function tearDown(): void
    {
        if (isset($this->writer)) {
            while ($this->writer->isTransactionActive()) {
                $this->writer->rollBack();
            }
            $this->writer->close();
        }
        if (isset($this->observer)) {
            $this->observer->executeStatement('DROP SCHEMA IF EXISTS ' . $this->schema . ' CASCADE');
            $this->observer->close();
        }
    }

    /**
     * A preparing session of a new member's player for a new video.
     *
     * @return array{Uuid, Uuid, Uuid} the session, its owner and the owner's playback client
     */
    private function openSession(): array
    {
        $owner = Uuid::generate();
        $client = Uuid::v7();
        $video = new PublicId();
        $this->writer->executeStatement(
            "INSERT INTO users (id, public_id, name, email, password, created_at, updated_at) VALUES (?, ?, 'Disc menu member', ?, 'hash', clock_timestamp(), clock_timestamp())",
            [$owner->toString(), new PublicId()->toString(), $owner->toString() . '@baander.app'],
        );
        $this->writer->executeStatement(
            "INSERT INTO videos (id, public_id, path, hash, created_at, updated_at) VALUES (?, ?, '/media/disc-menu-session/VIDEO_TS', ?, clock_timestamp(), clock_timestamp())",
            [Uuid::generate()->toString(), $video->toString(), bin2hex(random_bytes(16))],
        );

        return [$this->store->open(Uuid::v7(), $owner, $client, $video)->id, $owner, $client];
    }

    /** Moves an instant column into the past, as if that much time had passed since it was written. */
    private function age(Uuid $sessionId, string $column, int $seconds): void
    {
        $this->observer->executeStatement(
            sprintf('UPDATE disc_menu_sessions SET %s = clock_timestamp() - make_interval(secs => :seconds) WHERE id = :id', $column),
            ['seconds' => $seconds, 'id' => $sessionId->toString()],
        );
    }

    /** @return array<string, mixed> the committed row */
    private function row(Uuid $sessionId): array
    {
        $row = $this->observer->fetchAssociative('SELECT * FROM disc_menu_sessions WHERE id = :id', ['id' => $sessionId->toString()]);
        self::assertIsArray($row);

        return $row;
    }
}
