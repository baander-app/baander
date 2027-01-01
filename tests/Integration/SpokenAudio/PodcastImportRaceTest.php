<?php

declare(strict_types=1);

namespace App\Tests\Integration\SpokenAudio;

use App\Shared\Domain\Model\Uuid;
use App\Tests\Fixtures\Catalog\ArtistImportIdentityRace;
use App\Tests\Fixtures\Party\PartyRaceChild;
use App\Tests\Fixtures\Party\RacesAccountDeletion;
use App\Tests\Fixtures\SpokenAudio\PodcastFilingRace;
use App\Tests\Support\FixtureTables;
use PHPUnit\Framework\TestCase;

/** Two workers import episodes of one show at once, as when its folder has more files than one message holds. */
final class PodcastImportRaceTest extends TestCase
{
    use RacesAccountDeletion {
        setUp as private setUpRace;
    }

    private const array PATHS = ['Harbour Talk/01.mp3', 'Harbour Talk/02.mp3'];

    private Uuid $library;

    protected function setUp(): void
    {
        $this->setUpRace();
        FixtureTables::copy($this->observer, ['libraries', 'library_file_index', 'podcast_shows', 'podcast_episodes', 'podcast_chapters', 'podcast_show_choices']);
        $this->library = Uuid::v7();
        $this->observer->executeStatement(
            "INSERT INTO libraries (id, public_id, name, slug, path, type, filesystem_type, sort_order, created_at, updated_at)
             VALUES (?, 'podcastLibrary0000001', 'Podcasts', 'podcasts', '/media/podcasts', 'podcast', 'local', 0, now(), now())",
            [$this->library->toString()],
        );
        foreach (self::PATHS as $path) {
            $this->observer->executeStatement(
                "INSERT INTO library_file_index (id, library_id, path, hash, size, extension, modified_at, discovered_at, available) VALUES (?, ?, ?, ?, 1000, 'mp3', 0, now(), true)",
                [Uuid::v7()->toString(), $this->library->toString(), PodcastFilingRace::ROOT . $path, "hash {$path}"],
            );
        }
    }

    public function testTheSecondWorkerWaitsAndCompletesTheShowOfTheFirst(): void
    {
        $second = null;
        $wait = null;

        PodcastFilingRace::file(ArtistImportIdentityRace::entityManager($this->writer), $this->library, self::PATHS[0], function () use (&$second, &$wait): void {
            $second = PartyRaceChild::start('../SpokenAudio/podcast-filing.php', 'podcast_filing_', $this->schema, 'file', $this->library->toString(), self::PATHS[1]);
            $this->children[] = $second;
            $wait = $this->awaitWait($second, advisory: true);
        });

        self::assertSame('advisory', $wait);
        self::assertNotNull($second);
        self::assertSame(['done' => true], $this->finish($second));
        self::assertSame([['Harbour Talk', 2]], $this->observer->fetchAllNumeric('SELECT show.title, count(*) FROM podcast_shows show JOIN podcast_episodes episode ON episode.show_id = show.id GROUP BY show.id'));
    }
}
