<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Tests\Fixtures\Catalog\ArtistImportIdentityRace;
use App\Tests\Fixtures\Catalog\MatchApplyRace;
use App\Tests\Fixtures\Shared\BlockedLockWait;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * An album or artist gets another cover while a handler is about to change it. The handler has read the owner before, and
 * waits for the lock of its row. What it read is not true any more then, and a picture that it overlooks stays as an image
 * that nobody shows.
 */
final class CoverRaceTest extends TestCase
{
    private Connection $writer;
    private Connection $observer;
    private string $schema;

    /** @var array{album: string, albumPublicId: string, postMalone: string, ...} */
    private array $seed;

    /** @var array{process: resource, output: resource, application: string}|null */
    private ?array $child = null;

    protected function setUp(): void
    {
        if (!getenv('OUTBOX_TEST_DATABASE_URL')) {
            self::markTestSkipped('Set OUTBOX_TEST_DATABASE_URL to a disposable PostgreSQL database.');
        }
        $this->schema = 'cover_race_' . bin2hex(random_bytes(8));
        $this->observer = ArtistImportIdentityRace::connect('public');
        $this->observer->executeStatement('CREATE SCHEMA ' . $this->schema);
        $this->observer->executeStatement('SET search_path TO ' . $this->schema . ', public');
        MatchApplyRace::copyTables($this->observer);
        $tag = bin2hex(random_bytes(4));
        $this->seed = MatchApplyRace::seed($this->observer, $tag);
        $this->writer = ArtistImportIdentityRace::connect($this->schema);
    }

    protected function tearDown(): void
    {
        if (isset($this->writer)) {
            while ($this->writer->isTransactionActive()) {
                $this->writer->rollBack();
            }
            $this->writer->close();
        }
        if ($this->child !== null) {
            // The test failed while the child ran; its own failure is the one to report.
            try {
                ArtistImportIdentityRace::finish($this->child);
            } catch (\RuntimeException|\JsonException) {
            }
        }
        if (isset($this->observer)) {
            $this->observer->executeStatement('DROP SCHEMA IF EXISTS ' . $this->schema . ' CASCADE');
            $this->observer->close();
        }
    }

    /** @param 'album'|'artist' $owner */
    #[TestWith(['album'])]
    #[TestWith(['artist'])]
    public function testARemovalTakesTheCoverThatIsThereThen(string $owner): void
    {
        $former = $this->cover($this->observer, $owner);

        $answer = $this->while(fn () => $this->cover($this->writer, $owner), 'remove', $owner, $this->publicId($owner));

        self::assertSame(['removed' => true], $answer);
        // Whoever replaced the former one discards it.
        self::assertSame([$former], $this->images());
        self::assertNull($this->shown($owner));
    }

    /** @param 'album'|'artist' $owner */
    #[TestWith(['album'])]
    #[TestWith(['artist'])]
    public function testAnUploadReplacesTheCoverThatIsThereThen(string $owner): void
    {
        $meanwhile = null;
        $answer = $this->while(function () use ($owner, &$meanwhile): void {
            $meanwhile = $this->cover($this->writer, $owner);
        }, 'set', $owner, $this->publicId($owner));

        self::assertSame(['stored' => true], $answer);
        $images = $this->images();
        self::assertCount(1, $images);
        self::assertNotContains($meanwhile, $images);
        self::assertSame($images[0], $this->shown($owner));
    }

    public function testThePictureOfAFileDoesNotReplaceACoverThatCameMeanwhile(): void
    {
        $chosen = null;
        $answer = $this->while(function () use (&$chosen): void {
            $chosen = $this->cover($this->writer, 'album');
        }, 'extract', $this->seed['album']);

        self::assertSame(['files' => 0], $answer);
        self::assertSame([$chosen], $this->images());
        self::assertSame($chosen, $this->shown('album'));
    }

    /**
     * Makes the change in a transaction that stays open until the child waits for it.
     *
     * @param \Closure(): mixed $change
     *
     * @return array<string, mixed> what the child answers
     */
    private function while(\Closure $change, string ...$arguments): array
    {
        $this->writer->beginTransaction();
        $change();
        $application = 'cover_race_' . bin2hex(random_bytes(6));
        $output = tmpfile();
        self::assertIsResource($output);
        $process = proc_open(
            [PHP_BINARY, dirname(__DIR__) . '/Fixtures/Catalog/cover-race.php', $this->schema, $application, ...$arguments],
            [0 => ['file', '/dev/null', 'r'], 1 => $output, 2 => $output],
            $pipes,
        );
        self::assertIsResource($process);
        $this->child = ['process' => $process, 'output' => $output, 'application' => $application];
        BlockedLockWait::await($this->observer, $this->child, (int) $this->writer->fetchOne('SELECT pg_backend_pid()'));
        $this->writer->commit();
        $answer = ArtistImportIdentityRace::finish($this->child, $this->observer);
        $this->child = null;

        return $answer;
    }

    /**
     * Gives the owner another cover.
     *
     * @param 'album'|'artist' $owner
     */
    private function cover(Connection $connection, string $owner): string
    {
        $image = new Uuid()->toString();
        $connection->executeStatement("SELECT 1 FROM {$owner}s WHERE id = ? FOR NO KEY UPDATE", [$this->id($owner)]);
        $connection->executeStatement(
            "INSERT INTO images (id, public_id, path, extension, mime_type, size, width, height, imageable_type, {$owner}_id, created_at, updated_at) VALUES (?, ?, ?, 'png', 'image/png', 1, 1, 1, ?, ?, now(), now())",
            [$image, new PublicId()->toString(), "images/{$owner}/{$image}.png", $owner, $this->id($owner)],
        );
        $connection->executeStatement("UPDATE {$owner}s SET cover_image_id = ? WHERE id = ?", [$image, $this->id($owner)]);

        return $image;
    }

    /** @param 'album'|'artist' $owner */
    private function id(string $owner): string
    {
        return $owner === 'album' ? $this->seed['album'] : $this->seed['postMalone'];
    }

    /** @param 'album'|'artist' $owner */
    private function publicId(string $owner): string
    {
        return (string) $this->observer->fetchOne("SELECT public_id FROM {$owner}s WHERE id = ?", [$this->id($owner)]);
    }

    /** @param 'album'|'artist' $owner */
    private function shown(string $owner): ?string
    {
        return $this->observer->fetchOne("SELECT cover_image_id::text FROM {$owner}s WHERE id = ?", [$this->id($owner)]);
    }

    /** @return list<string> */
    private function images(): array
    {
        return $this->observer->fetchFirstColumn('SELECT id::text FROM images ORDER BY created_at');
    }
}
