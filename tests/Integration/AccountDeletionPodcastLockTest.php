<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use App\SpokenAudio\Application\Command\ReportEpisodePositionCommand;
use App\SpokenAudio\Application\Command\SetShowOrderCommand;
use App\SpokenAudio\Application\CommandHandler\ListeningChange;
use App\SpokenAudio\Application\CommandHandler\ListeningProgress;
use App\SpokenAudio\Application\CommandHandler\ReportEpisodePositionHandler;
use App\SpokenAudio\Application\CommandHandler\SetShowOrderHandler;
use App\SpokenAudio\Application\CommandHandler\ShowChoiceChange;
use App\SpokenAudio\Application\Port\BookTimelinesInterface;
use App\SpokenAudio\Application\Port\EpisodeTimelinesInterface;
use App\SpokenAudio\Application\Port\ShowChoiceStoreInterface;
use App\SpokenAudio\Application\Query\ShowChoice;
use App\SpokenAudio\Domain\Model\PodcastEpisode;
use App\SpokenAudio\Domain\Model\PodcastShow;
use App\SpokenAudio\Domain\ValueObject\AudioCondition;
use App\SpokenAudio\Domain\ValueObject\AudioFileContents;
use App\SpokenAudio\Domain\ValueObject\BookTimeline;
use App\SpokenAudio\Domain\ValueObject\DateSource;
use App\SpokenAudio\Domain\ValueObject\EpisodeDate;
use App\SpokenAudio\Domain\ValueObject\EpisodeFacts;
use App\SpokenAudio\Domain\ValueObject\ShowFacts;
use App\SpokenAudio\Infrastructure\Doctrine\ListeningPositionStore;
use App\SpokenAudio\Infrastructure\Doctrine\Repository\PodcastRepository;
use App\SpokenAudio\Infrastructure\Doctrine\ShowChoiceStore;
use App\Tests\Fixtures\Catalog\ArtistImportIdentityRace;
use App\Tests\Fixtures\Party\PartyCreationRace;
use App\Tests\Fixtures\Party\PartyRaceChild;
use App\Tests\Fixtures\Party\RacesAccountDeletion;
use App\Tests\Fixtures\SpokenAudio\PodcastFilingRace;
use App\Tests\Support\FixtureTables;
use Closure;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\NativeClock;

/**
 * Position reports and choices lock the member, then the episode or the show, then their own row; an
 * import removes emptied shows in the order of their IDs, in which an account deletion locks the
 * member's choices. Each test makes two of them meet between two locks of the production code, and both
 * must complete.
 */
final class AccountDeletionPodcastLockTest extends TestCase
{
    use RacesAccountDeletion {
        setUp as private setUpRace;
    }

    private const int HOUR = 3_600_000;

    private Uuid $library;

    /** @var array{id: Uuid, publicId: string, email: string} */
    private array $member;

    /** @var array{PodcastShow, PodcastShow} in the order of their IDs */
    private array $shows;
    private PodcastEpisode $episode;

    protected function setUp(): void
    {
        $this->setUpRace();
        FixtureTables::copy($this->observer, ['libraries', 'library_file_index', 'podcast_shows', 'podcast_episodes', 'podcast_chapters', 'podcast_show_choices', 'listening_positions']);
        foreach (['podcast_show_choices', 'listening_positions'] as $table) {
            $this->observer->executeStatement("ALTER TABLE {$table} ADD CONSTRAINT fk_{$table}_user_id FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE");
        }
        $this->library = Uuid::v7();
        $this->observer->executeStatement(
            "INSERT INTO libraries (id, public_id, name, slug, path, type, filesystem_type, sort_order, created_at, updated_at)
             VALUES (?, 'podcastLibrary0000001', 'Podcasts', 'podcasts', '/media/podcasts', 'podcast', 'local', 0, now(), now())",
            [$this->library->toString()],
        );
        $this->member = $this->user('Member');
        $podcasts = new PodcastRepository(ArtistImportIdentityRace::entityManager($this->writer));
        $this->shows = [
            PodcastShow::create($this->library, 'Harbour Talk', new ShowFacts('Harbour Talk')),
            PodcastShow::create($this->library, 'Sea Notes', new ShowFacts('Sea Notes')),
        ];
        array_map($podcasts->addShow(...), $this->shows);
        self::assertLessThan($this->shows[1]->getId()->toString(), $this->shows[0]->getId()->toString());
        $this->episode = PodcastEpisode::create(
            $this->shows[0]->getId(),
            $this->library,
            PodcastFilingRace::ROOT . 'Harbour Talk/01.mp3',
            'Harbour Talk/01.mp3',
            'hash',
            1000,
            new AudioFileContents(AudioCondition::Readable, 'audio', self::HOUR),
            new EpisodeFacts('The Old Pier', EpisodeDate::fromText('2026-03-01', DateSource::Tag)),
        );
        $podcasts->addEpisode($this->episode);
    }

    public function testADeletionThatMeetsAPositionReport(): void
    {
        $this->report(50_000);
        $deletion = null;

        $this->report(60_000, function () use (&$deletion): void {
            $deletion = $this->start('delete', $this->member['email']);
            self::assertSame('users ' . $this->member['id']->toString(), $this->awaitWait($deletion), 'It waits before it holds a position.');
        });

        self::assertNotNull($deletion);
        self::assertSame(['done' => true], $this->finish($deletion));
        self::assertSame([], $this->positions());
    }

    public function testADeletionThatMeetsAChoice(): void
    {
        $this->choose(0);
        $deletion = null;
        $choices = $this->createStub(ShowChoiceStoreInterface::class);
        $store = new ShowChoiceStore($this->writer);
        $choices->method('holdShow')->willReturnCallback($store->holdShow(...));
        $choices->method('setOrder')->willReturnCallback(function (Uuid $member, Uuid $show, bool $oldestFirst) use ($store, &$deletion): void {
            $deletion = $this->start('delete', $this->member['email']);
            self::assertSame('users ' . $this->member['id']->toString(), $this->awaitWait($deletion), 'It waits before it holds a choice.');
            $store->setOrder($member, $show, $oldestFirst);
        });
        $choices->method('find')->willReturnCallback(static fn (): ShowChoice => new ShowChoice());

        new SetShowOrderHandler(
            new ShowChoiceChange(new ListeningPositionStore($this->writer), $choices, PartyCreationRace::transaction(ArtistImportIdentityRace::entityManager($this->writer), null)),
            $choices,
        )(new SetShowOrderCommand($this->member['id'], $this->shows[0]->getPublicId(), LibraryReadScope::unrestricted(), true));

        self::assertNotNull($deletion);
        self::assertSame(['done' => true], $this->finish($deletion));
        self::assertSame(0, $this->observer->fetchOne('SELECT count(*) FROM podcast_show_choices'));
    }

    public function testADeletionThatMeetsTheRemovalOfEmptiedShows(): void
    {
        // A cascade that scans the table reaches the later show first; no plan promises it another order.
        $this->observer->executeStatement('ALTER TABLE podcast_show_choices DROP CONSTRAINT podcast_show_choices_pkey');
        $this->observer->executeStatement('DELETE FROM podcast_episodes');
        $this->choose(1);
        $this->choose(0);
        $this->gate->beginTransaction();
        $this->gate->executeQuery('SELECT 1 FROM podcast_show_choices WHERE show_id = ? FOR UPDATE', [$this->shows[1]->getId()->toString()])->free();
        $deletion = $this->start('delete', $this->member['email']);
        self::assertStringStartsWith('podcast_show_choices', $this->awaitWait($deletion));
        $removal = $this->startFiling('remove', $this->shows[1]->getId()->toString(), $this->shows[0]->getId()->toString());
        self::assertStringStartsWith('podcast_show_choices', $this->awaitWait($removal));

        $this->gate->rollBack();

        self::assertSame(['done' => true], $this->finish($deletion));
        self::assertSame(['done' => true], $this->finish($removal));
        self::assertSame(0, $this->observer->fetchOne('SELECT count(*) FROM podcast_shows'));
    }

    /** A position checks its foreign key on the row that the import gives another path. */
    public function testAPositionReportThatMeetsTheImportOfARenamedFolder(): void
    {
        $this->observer->executeStatement(
            "INSERT INTO library_file_index (id, library_id, path, hash, size, extension, modified_at, discovered_at, available) VALUES (?, ?, ?, 'hash', 1000, 'mp3', 0, now(), true)",
            [Uuid::v7()->toString(), $this->library->toString(), PodcastFilingRace::ROOT . 'Harbour/01.mp3'],
        );
        $import = null;

        $this->report(60_000, function () use (&$import): void {
            $import = $this->startFiling('move', $this->library->toString(), 'Harbour Talk/01.mp3', 'Harbour/01.mp3');
            self::assertStringStartsWith('podcast_episodes', $this->awaitWait($import));
        });

        self::assertNotNull($import);
        self::assertSame(['done' => true], $this->finish($import));
        self::assertSame([[$this->episode->getId()->toString(), 60_000]], $this->positions());
        self::assertSame('Harbour/01.mp3', $this->observer->fetchOne('SELECT relative_path FROM podcast_episodes'));
    }

    /** @param (Closure(): void)|null $betweenLockAndWrite */
    private function report(int $offset, ?Closure $betweenLockAndWrite = null): void
    {
        $positions = new ListeningPositionStore($this->writer);
        $timelines = $this->createStub(EpisodeTimelinesInterface::class);
        $timelines->method('of')->willReturnCallback(function () use ($betweenLockAndWrite): BookTimeline {
            $betweenLockAndWrite?->__invoke();

            return new BookTimeline([$this->episode->getPublicId()->toString() => self::HOUR]);
        });

        new ReportEpisodePositionHandler(
            new ListeningChange(
                $positions,
                $this->createStub(BookTimelinesInterface::class),
                $timelines,
                PartyCreationRace::transaction(ArtistImportIdentityRace::entityManager($this->writer), null),
            ),
            new ListeningProgress($positions, new NativeClock()),
        )(new ReportEpisodePositionCommand(
            $this->member['id'],
            $this->episode->getPublicId(),
            LibraryReadScope::unrestricted(),
            $this->episode->getPublicId(),
            $offset,
            new DateTimeImmutable(),
        ));
    }

    private function choose(int $show): void
    {
        $this->observer->executeStatement(
            'INSERT INTO podcast_show_choices (user_id, show_id, oldest_first) VALUES (?, ?, TRUE)',
            [$this->member['id']->toString(), $this->shows[$show]->getId()->toString()],
        );
    }

    /** @return array{process: resource, output: resource, application: string} */
    private function startFiling(string ...$arguments): array
    {
        $child = PartyRaceChild::start('../SpokenAudio/podcast-filing.php', 'podcast_filing_', $this->schema, ...$arguments);
        $this->children[] = $child;

        return $child;
    }

    /** @return list<list<mixed>> */
    private function positions(): array
    {
        return $this->observer->fetchAllNumeric('SELECT podcast_episode_id, time_ms FROM listening_positions');
    }
}
