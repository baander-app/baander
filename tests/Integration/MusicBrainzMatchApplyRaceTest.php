<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Catalog\Application\Command\MusicBrainzMatch\ApplyMatchCommand;
use App\Catalog\Application\Query\MusicBrainzMatch\MatchItemType;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Tests\Fixtures\Catalog\ArtistImportIdentityRace;
use App\Tests\Fixtures\Catalog\ArtistMergeRace;
use App\Tests\Fixtures\Catalog\MatchApplyRace;
use App\Tests\Fixtures\Catalog\MatchSelections;
use App\Tests\Fixtures\Catalog\RetagLockRace;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use PHPUnit\Framework\TestCase;

/**
 * A match apply and an import that credits an artist the apply would merge away serialize on the
 * artist's import key, which the apply takes before it locks any row: the artist ends present and
 * credited, or absent and uncredited, never credited while deleted. Each test holds one side's
 * transaction open in the test session while the other side runs in a child process, waits until
 * the child waits on a lock, then commits. The tables copy the migrated ones without their
 * PGroonga indexes or triggers; the foreign keys of credits are added back, and those of plays and
 * images to artists.
 */
final class MusicBrainzMatchApplyRaceTest extends TestCase
{
    private Connection $writer;
    private Connection $observer;
    private string $schema;
    private string $tag;
    /** @var array{process: resource, output: resource, application: string}|null */
    private ?array $child = null;

    protected function setUp(): void
    {
        if (!getenv('OUTBOX_TEST_DATABASE_URL')) {
            self::markTestSkipped('Set OUTBOX_TEST_DATABASE_URL to a disposable PostgreSQL database.');
        }

        $this->tag = random_bytes(4) |> bin2hex(...);
        $this->schema = 'match_apply_race_' . (random_bytes(8) |> bin2hex(...));
        $this->observer = ArtistImportIdentityRace::connect('public');
        self::assertStringStartsWith('18.', (string) $this->observer->fetchOne('SHOW server_version'));
        // The reads after each lock see a competing commit only under READ COMMITTED.
        self::assertSame('read committed', $this->observer->fetchOne('SHOW default_transaction_isolation'));
        $this->observer->executeStatement('CREATE SCHEMA ' . $this->schema);
        $this->observer->executeStatement('SET search_path TO ' . $this->schema . ', public');
        MatchApplyRace::copyTables($this->observer);
        foreach (['media_activities', 'images'] as $table) {
            $this->observer->executeStatement("ALTER TABLE {$table} ADD CONSTRAINT fk_{$table}_artist_id FOREIGN KEY (artist_id) REFERENCES artists (id) ON DELETE SET NULL");
        }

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

    /**
     * The apply merges the duet's combined artist into Post Malone while an import credits an
     * artist of that name on another song. The import waits on the artist's name key, which the
     * apply took with every other key before it locked a row, and then finds the artist gone and
     * creates it anew. Without that key the import would find the artist the apply is deleting,
     * wait on its row instead, and fail on the credit's foreign key once the apply commits.
     */
    public function testAnImportCreditingAnArtistTheApplyMergesWaitsAndThenCreatesTheArtistAnew(): void
    {
        $seed = MatchApplyRace::seed($this->observer, $this->tag);
        $manager = ArtistImportIdentityRace::entityManager($this->writer);
        $lookup = MatchApplyRace::lookup($this->tag);
        $selection = MatchApplyRace::compare($manager, $lookup, $seed['albumPublicId']) |> MatchSelections::defaults(...);
        $handler = MatchApplyRace::handler($manager, $lookup, function () use ($seed): void {
            $this->child = MatchApplyRace::start($this->schema, 'import', ['name' => MatchApplyRace::duet($this->tag), 'songId' => $seed['otherSong']]);
            ArtistImportIdentityRace::awaitAdvisoryLockWait($this->observer, $this->child);
        });

        $result = ApplyMatchCommand::manual(MatchItemType::Album, $seed['albumPublicId'], MatchApplyRace::RELEASE_ID, $selection) |> $handler(...);
        self::assertNotNull($this->child);
        $import = ArtistImportIdentityRace::finish($this->child, $this->observer);
        $this->child = null;

        self::assertCount(1, $result->mergedArtists);
        self::assertArrayHasKey('artist', $import, 'The import credited its artist: ' . json_encode($import));
        self::assertNotSame($seed['duetArtist'], $import['artist'], 'The merged artist is gone; the import created a new one.');
        self::assertSame(
            [[MatchApplyRace::duet($this->tag), 'primary', MatchApplyRace::duet($this->tag)]],
            MatchApplyRace::songCredits($this->observer, $seed['otherSong']),
        );
        self::assertSame(
            [[MatchApplyRace::postMalone($this->tag), 'primary', MatchApplyRace::duet($this->tag)], [MatchApplyRace::lukeCombs($this->tag), 'featured', MatchApplyRace::lukeCombs($this->tag)]],
            MatchApplyRace::songCredits($this->observer, $seed['duetSong']),
        );
        self::assertFalse($this->observer->fetchOne('SELECT 1 FROM artists WHERE id = ?', [$seed['duetArtist']]));
    }

    /**
     * The import credits the combined artist on another song first and holds its transaction open.
     * The apply, compared before the import, waits on the artist's name key before it locks any row,
     * then reads the credits again under its locks: the artist holds a credit elsewhere now, so it
     * keeps the artist. An apply that left the artists it may merge out of its sorted key pass, or
     * locked their rows first, would wait on the row the import's credit holds instead of on the key.
     */
    public function testAnArtistAnImportCreditedWhileTheApplyWaitedIsKeptWithItsCredit(): void
    {
        $seed = MatchApplyRace::seed($this->observer, $this->tag);
        $selection = MatchApplyRace::compare(ArtistImportIdentityRace::entityManager($this->writer), MatchApplyRace::lookup($this->tag), $seed['albumPublicId'])
            |> MatchSelections::defaults(...);
        self::assertCount(1, $selection->artistActions, 'The admin saw the combined artist merge into Post Malone.');

        $this->writer->beginTransaction();
        $identity = ArtistImportIdentityRace::identities([[MatchApplyRace::duet($this->tag), []]])[0];
        $importedArtist = (ArtistImportIdentityRace::entityManager($this->writer) |> ArtistImportIdentityRace::resolver(...))->resolve([$identity])[$identity->key()]->toString();
        $this->writer->executeStatement(
            "INSERT INTO artist_song (id, artist_id, song_id, role, credited_name) VALUES (gen_random_uuid(), ?, ?, 'primary', ?)",
            [$importedArtist, $seed['otherSong'], MatchApplyRace::duet($this->tag)],
        );
        $this->child = MatchApplyRace::start($this->schema, 'apply', [
            'tag' => $this->tag,
            'albumPublicId' => $seed['albumPublicId'],
            'selection' => MatchSelections::toArray($selection),
        ]);
        self::assertSame('advisory', RetagLockRace::awaitLockWait($this->observer, $this->child)['waitsOn'], 'The apply takes the import keys before any row.');
        $this->writer->commit();
        $apply = ArtistImportIdentityRace::finish($this->child, $this->observer);
        $this->child = null;

        self::assertSame($seed['duetArtist'], $importedArtist);
        self::assertSame(['outcome' => 'applied', 'merged' => [], 'removed' => []], $apply);
        self::assertSame(
            [[MatchApplyRace::duet($this->tag), 'primary', MatchApplyRace::duet($this->tag)]],
            MatchApplyRace::songCredits($this->observer, $seed['otherSong']),
        );
        self::assertSame(
            [[MatchApplyRace::postMalone($this->tag), 'primary', MatchApplyRace::duet($this->tag)], [MatchApplyRace::lukeCombs($this->tag), 'featured', MatchApplyRace::lukeCombs($this->tag)]],
            MatchApplyRace::songCredits($this->observer, $seed['duetSong']),
        );
    }

    /**
     * The apply has written everything and holds all its locks when a member plays songs of its artists for
     * the first time. Post Malone, whom it credited and gave his MusicBrainz ID, can be played at once. Only
     * the combined artist, which it merged into him, has to be waited for.
     */
    public function testAMemberPlaysTheArtistsOfAnApplyForTheFirstTimeBeforeItCommits(): void
    {
        $seed = MatchApplyRace::seed($this->observer, $this->tag);
        $manager = ArtistImportIdentityRace::entityManager($this->writer);
        $lookup = MatchApplyRace::lookup($this->tag);
        $selection = MatchApplyRace::compare($manager, $lookup, $seed['albumPublicId']) |> MatchSelections::defaults(...);
        $this->observer->executeStatement("SET lock_timeout = '100ms'");
        $play = fn (string $artist): int|string => $this->observer->executeStatement(
            "INSERT INTO media_activities (id, public_id, user_id, activity_type, song_id, artist_id, play_count, created_at, updated_at) VALUES (gen_random_uuid(), ?, gen_random_uuid(), 'play', ?, ?, 1, now(), now())",
            [new PublicId()->toString(), $seed['soloSong'], $artist],
        );
        $waited = null;

        $result = ApplyMatchCommand::manual(MatchItemType::Album, $seed['albumPublicId'], MatchApplyRace::RELEASE_ID, $selection)
            |> MatchApplyRace::handler($manager, $lookup, function () use ($play, $seed, &$waited): void {
                $play($seed['postMalone']);
                try {
                    $play($seed['duetArtist']);
                } catch (DriverException $exception) {
                    $waited = $exception->getSQLState();
                }
            });

        self::assertCount(1, $result->mergedArtists);
        self::assertSame('55P03', $waited, 'The combined artist is merged away in this transaction.');
        self::assertSame([$seed['postMalone']], $this->observer->fetchFirstColumn('SELECT artist_id::text FROM media_activities'));
        self::assertSame(MatchApplyRace::artistId(MatchApplyRace::postMalone($this->tag)), $this->observer->fetchOne('SELECT mbid FROM artists WHERE id = ?', [$seed['postMalone']]));
    }

    /**
     * An admin stores a cover for the combined artist while an apply that is going to merge it holds its row.
     * The image names the artist, so storing it before the row is locked would hold the merge up, while the
     * save of the artist waits for the apply.
     */
    public function testACoverForAnArtistThatAnApplyIsAboutToMergeWaitsBeforeItStoresTheImage(): void
    {
        $seed = MatchApplyRace::seed($this->observer, $this->tag);
        $merges = ArtistImportIdentityRace::entityManager($this->writer) |> ArtistMergeRace::merges(...);
        $artists = array_map(Uuid::fromString(...), [$seed['duetArtist'], $seed['postMalone']]);
        $this->writer->beginTransaction();
        $merges->lockInIdOrder($artists);
        $this->child = MatchApplyRace::start($this->schema, 'cover', [
            'artistPublicId' => $this->observer->fetchOne('SELECT public_id FROM artists WHERE id = ?', [$seed['duetArtist']]),
        ]);
        RetagLockRace::awaitLockWait($this->observer, $this->child);

        $removal = $merges->merge(...$artists);
        $this->writer->commit();
        $cover = ArtistImportIdentityRace::finish($this->child, $this->observer);
        $this->child = null;

        self::assertSame(['notFound' => true], $cover);
        self::assertSame([], $removal->imagesToDiscard);
        self::assertSame(0, $this->observer->fetchOne('SELECT count(*) FROM images'));
    }

    /** The artist that stays takes over the cover of the merged one, and the details that the apply writes. */
    public function testACoverForTheArtistThatStaysReplacesTheOneFromTheMergeAndKeepsWhatTheApplyWrote(): void
    {
        $seed = MatchApplyRace::seed($this->observer, $this->tag);
        $merges = ArtistImportIdentityRace::entityManager($this->writer) |> ArtistMergeRace::merges(...);
        $artists = array_map(Uuid::fromString(...), [$seed['duetArtist'], $seed['postMalone']]);
        $former = new Uuid()->toString();
        $this->observer->executeStatement(
            "INSERT INTO images (id, public_id, path, extension, mime_type, size, width, height, imageable_type, artist_id, created_at, updated_at) VALUES (?, ?, 'images/artist/former.png', 'png', 'image/png', 1, 1, 1, 'artist', ?, now(), now())",
            [$former, new PublicId()->toString(), $seed['duetArtist']],
        );
        $this->observer->executeStatement('UPDATE artists SET cover_image_id = ? WHERE id = ?', [$former, $seed['duetArtist']]);
        $this->writer->beginTransaction();
        $merges->lockInIdOrder($artists);
        $this->child = MatchApplyRace::start($this->schema, 'cover', [
            'artistPublicId' => $this->observer->fetchOne('SELECT public_id FROM artists WHERE id = ?', [$seed['postMalone']]),
        ]);
        RetagLockRace::awaitLockWait($this->observer, $this->child);

        self::assertSame([], $merges->merge(...$artists)->imagesToDiscard, 'The cover moves with the merge.');
        $this->writer->executeStatement("UPDATE artists SET disambiguation = 'from the match' WHERE id = ?", [$seed['postMalone']]);
        $this->writer->commit();
        ArtistImportIdentityRace::finish($this->child, $this->observer);
        $this->child = null;

        $images = $this->observer->fetchFirstColumn('SELECT id FROM images');
        self::assertCount(1, $images);
        self::assertNotContains($former, $images);
        self::assertSame(
            ['cover_image_id' => $images[0], 'disambiguation' => 'from the match'],
            $this->observer->fetchAssociative('SELECT cover_image_id, disambiguation FROM artists WHERE id = ?', [$seed['postMalone']]),
        );
    }
}
