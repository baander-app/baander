<?php

declare(strict_types=1);

namespace App\Tests\Integration\SpokenAudio;

use App\Shared\Domain\Model\Uuid;
use App\Tests\Fixtures\Catalog\ArtistImportIdentityRace;
use App\Tests\Fixtures\Party\PartyRaceChild;
use App\Tests\Fixtures\Party\RacesAccountDeletion;
use App\Tests\Fixtures\SpokenAudio\AudiobookFilingRace;
use App\Tests\Support\FixtureTables;
use PHPUnit\Framework\TestCase;

/** Two workers import the discs of one book at the same time. */
final class AudiobookImportRaceTest extends TestCase
{
    use RacesAccountDeletion {
        setUp as private setUpRace;
    }

    private Uuid $library;

    protected function setUp(): void
    {
        $this->setUpRace();
        FixtureTables::copy($this->observer, ['libraries', 'library_file_index', 'audiobooks', 'audiobook_files', 'audiobook_chapters']);
        $this->library = Uuid::v7();
        $this->observer->executeStatement(
            "INSERT INTO libraries (id, public_id, name, slug, path, type, filesystem_type, sort_order, created_at, updated_at)
             VALUES (?, 'audiobookLibrary00001', 'Audiobooks', 'audiobooks', '/media/audiobooks', 'audiobook', 'local', 0, now(), now())",
            [$this->library->toString()],
        );
        foreach ([...AudiobookFilingRace::paths(1), ...AudiobookFilingRace::paths(2)] as $path) {
            $this->observer->executeStatement(
                "INSERT INTO library_file_index (id, library_id, path, hash, size, extension, modified_at, discovered_at, available) VALUES (?, ?, ?, ?, 1000, 'mp3', 0, now(), true)",
                [Uuid::v7()->toString(), $this->library->toString(), AudiobookFilingRace::ROOT . $path, "hash {$path}"],
            );
        }
    }

    public function testTheSecondWorkerWaitsAndCompletesTheBookOfTheFirst(): void
    {
        $second = null;
        $wait = null;

        AudiobookFilingRace::file(ArtistImportIdentityRace::entityManager($this->writer), $this->library, 1, function () use (&$second, &$wait): void {
            $second = PartyRaceChild::start('../SpokenAudio/audiobook-filing.php', 'audiobook_filing_', $this->schema, $this->library->toString(), '2');
            $this->children[] = $second;
            $wait = $this->awaitWait($second, advisory: true);
        });

        self::assertSame('advisory', $wait);
        self::assertNotNull($second);
        self::assertSame(['done' => true], $this->finish($second));
        self::assertSame([['Salt Road', 240_000]], $this->observer->fetchAllNumeric('SELECT title, length_ms FROM audiobooks'));
        self::assertSame(
            [...AudiobookFilingRace::paths(1), ...AudiobookFilingRace::paths(2)],
            $this->observer->fetchFirstColumn('SELECT relative_path FROM audiobook_files ORDER BY position'),
        );
    }
}
