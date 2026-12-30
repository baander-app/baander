<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use App\SpokenAudio\Application\Command\ReportListeningPositionCommand;
use App\SpokenAudio\Application\CommandHandler\ListeningChange;
use App\SpokenAudio\Application\CommandHandler\ListeningProgress;
use App\SpokenAudio\Application\CommandHandler\ReportListeningPositionHandler;
use App\SpokenAudio\Application\Port\BookTimelinesInterface;
use App\SpokenAudio\Application\Port\EpisodeTimelinesInterface;
use App\SpokenAudio\Application\Query\ListeningState;
use App\SpokenAudio\Domain\Model\Audiobook;
use App\SpokenAudio\Domain\Model\AudiobookFile;
use App\SpokenAudio\Domain\ValueObject\AudioCondition;
use App\SpokenAudio\Domain\ValueObject\AudioFileContents;
use App\SpokenAudio\Domain\ValueObject\BookFacts;
use App\SpokenAudio\Domain\ValueObject\BookTimeline;
use App\SpokenAudio\Infrastructure\Doctrine\ListeningPositionStore;
use App\SpokenAudio\Infrastructure\Doctrine\Repository\AudiobookRepository;
use App\Tests\Fixtures\Catalog\ArtistImportIdentityRace;
use App\Tests\Fixtures\Party\PartyCreationRace;
use App\Tests\Fixtures\Party\PartyRaceChild;
use App\Tests\Fixtures\Party\RacesAccountDeletion;
use App\Tests\Support\FixtureTables;
use Closure;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\NativeClock;

/**
 * Position reports, joins of books and account deletions lock the member, the book and the position in
 * that order, and the positions of one member in the order of their books. Each test makes two of them
 * meet between two locks of the production code, and both must complete.
 */
final class AccountDeletionSpokenAudioLockTest extends TestCase
{
    use RacesAccountDeletion {
        setUp as private setUpRace;
    }

    private const int HOUR = 3_600_000;

    private Uuid $library;

    /** @var array{id: Uuid, publicId: string, email: string} */
    private array $member;

    /** @var array{Audiobook, Audiobook} in the order of their IDs, each with one file of an hour */
    private array $books;

    /** @var array{AudiobookFile, AudiobookFile} */
    private array $files;

    protected function setUp(): void
    {
        $this->setUpRace();
        FixtureTables::copy($this->observer, ['libraries', 'library_file_index', 'audiobooks', 'audiobook_files', 'audiobook_chapters', 'listening_positions']);
        $this->observer->executeStatement(
            'ALTER TABLE listening_positions ADD CONSTRAINT fk_listening_positions_user_id FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE',
        );
        $this->library = Uuid::v7();
        $this->observer->executeStatement(
            "INSERT INTO libraries (id, public_id, name, slug, path, type, filesystem_type, sort_order, created_at, updated_at)
             VALUES (?, 'audiobookLibrary00001', 'Audiobooks', 'audiobooks', '/media/audiobooks', 'audiobook', 'local', 0, now(), now())",
            [$this->library->toString()],
        );
        $this->member = $this->user('Member');
        [$first, $firstFile] = $this->book('Salt Road');
        [$second, $secondFile] = $this->book('Winter Letters');
        self::assertLessThan($second->getId()->toString(), $first->getId()->toString());
        $this->books = [$first, $second];
        $this->files = [$firstFile, $secondFile];
    }

    public function testADeletionThatMeetsAPositionReport(): void
    {
        $this->store(0, 40_000);
        $deletion = null;
        $wait = null;

        $stored = $this->report(0, 50_000, function () use (&$deletion, &$wait): void {
            $deletion = $this->start('delete', $this->member['email']);
            $wait = $this->awaitWait($deletion);
        });

        self::assertSame(50_000, $stored->place?->time);
        self::assertNotNull($deletion);
        self::assertSame('users ' . $this->member['id']->toString(), $wait, 'It waits before it holds a position.');
        self::assertSame(['done' => true], $this->finish($deletion));
        self::assertSame([], $this->positions());
    }

    public function testADeletionThatMeetsAJoin(): void
    {
        // A cascade that scans the table reaches the later book first; no plan promises it another order.
        $this->observer->executeStatement('ALTER TABLE listening_positions DROP CONSTRAINT uniq_listening_positions_user_id_audiobook_id');
        $staying = $this->user('Staying member');
        $this->store(1, 70_000);
        $this->store(0, 50_000);
        $this->store(1, 90_000, $staying['id']);
        $this->gate->beginTransaction();
        $this->gate->executeQuery(
            'SELECT 1 FROM listening_positions WHERE user_id = ? AND audiobook_id = ? FOR UPDATE',
            [$this->member['id']->toString(), $this->books[1]->getId()->toString()],
        )->free();
        $deletion = $this->start('delete', $this->member['email']);
        self::assertStringStartsWith('listening_positions', $this->awaitWait($deletion));
        $join = $this->startJoin();
        $this->awaitWait($join);

        $this->gate->rollBack();

        self::assertSame(['done' => true], $this->finish($deletion));
        self::assertSame(['done' => true], $this->finish($join));
        self::assertSame([[$staying['id']->toString(), $this->books[0]->getId()->toString(), self::HOUR + 90_000]], $this->positions());
    }

    public function testAPositionReportThatMeetsAJoinMovesWithTheFile(): void
    {
        $this->store(1, 50_000);
        $join = null;

        $this->report(1, 60_000, function () use (&$join): void {
            $join = $this->startJoin();
            self::assertStringStartsWith('audiobooks', $this->awaitWait($join));
        });

        self::assertNotNull($join);
        self::assertSame(['done' => true], $this->finish($join));
        self::assertSame([[$this->member['id']->toString(), $this->books[0]->getId()->toString(), self::HOUR + 60_000]], $this->positions());
    }

    /** The first report on a file checks its foreign key on the row that the import gives another path. */
    public function testAPositionReportThatMeetsTheImportOfARenamedFolder(): void
    {
        $this->indexed('Salt Road (2004)/01.mp3', $this->files[0]->getHash());
        $import = null;

        $this->report(0, 60_000, function () use (&$import): void {
            $import = PartyRaceChild::start('../SpokenAudio/audiobook-move.php', 'audiobook_move_', $this->schema, $this->library->toString(), 'Salt Road/01.mp3', 'Salt Road (2004)/01.mp3');
            $this->children[] = $import;
            self::assertStringStartsWith('audiobooks', $this->awaitWait($import));
        });

        self::assertNotNull($import);
        self::assertSame(['done' => true], $this->finish($import));
        self::assertSame([[$this->member['id']->toString(), $this->books[0]->getId()->toString(), 60_000]], $this->positions());
        self::assertSame('Salt Road (2004)/01.mp3', $this->observer->fetchOne('SELECT relative_path FROM audiobook_files WHERE id = ?', [$this->files[0]->getId()->toString()]));
    }

    /** @return array{Audiobook, AudiobookFile} */
    private function book(string $title): array
    {
        $manager = ArtistImportIdentityRace::entityManager($this->writer);
        $books = new AudiobookRepository($manager);
        $book = Audiobook::create($this->library, new BookFacts(title: $title));
        $books->add($book);
        $path = "{$title}/01.mp3";
        $file = AudiobookFile::create($book->getId(), $this->library, '/media/audiobooks/' . $path, $path, "hash {$title}", 1000, new AudioFileContents(AudioCondition::Readable, "audio {$title}", self::HOUR));
        $file->playAt(1);
        $books->addFile($file);
        $this->indexed($path, $file->getHash());

        return [$book, $file];
    }

    private function indexed(string $path, string $hash): void
    {
        $this->observer->executeStatement(
            "INSERT INTO library_file_index (id, library_id, path, hash, size, extension, modified_at, discovered_at, available) VALUES (?, ?, ?, ?, 1000, 'mp3', 0, now(), true)",
            [Uuid::v7()->toString(), $this->library->toString(), '/media/audiobooks/' . $path, $hash],
        );
    }

    /** @param Closure(): void $betweenLockAndWrite */
    private function report(int $book, int $offset, Closure $betweenLockAndWrite): ListeningState
    {
        $positions = new ListeningPositionStore($this->writer);
        $timelines = $this->createStub(BookTimelinesInterface::class);
        $timelines->method('of')->willReturnCallback(function (array $books) use ($book, $betweenLockAndWrite): array {
            $betweenLockAndWrite();

            return [$books[0] => new BookTimeline([$this->files[$book]->getPublicId()->toString() => self::HOUR])];
        });

        return new ReportListeningPositionHandler(
            new ListeningChange(
                $positions,
                $timelines,
                $this->createStub(EpisodeTimelinesInterface::class),
                PartyCreationRace::transaction(ArtistImportIdentityRace::entityManager($this->writer), null),
            ),
            new ListeningProgress($positions, new NativeClock()),
        )(new ReportListeningPositionCommand(
            $this->member['id'],
            $this->books[$book]->getPublicId(),
            LibraryReadScope::unrestricted(),
            $this->files[$book]->getPublicId(),
            $offset,
            new DateTimeImmutable(),
        ));
    }

    /** @return array{process: resource, output: resource, application: string} */
    private function startJoin(): array
    {
        $child = PartyRaceChild::start(
            '../SpokenAudio/audiobook-join.php',
            'audiobook_join_',
            $this->schema,
            $this->books[0]->getId()->toString(),
            $this->books[1]->getId()->toString(),
        );
        $this->children[] = $child;

        return $child;
    }

    private function store(int $book, int $offset, ?Uuid $member = null): void
    {
        $this->writer->insert('listening_positions', [
            'id' => Uuid::v7()->toString(),
            'user_id' => ($member ?? $this->member['id'])->toString(),
            'audiobook_id' => $this->books[$book]->getId()->toString(),
            'audiobook_file_id' => $this->files[$book]->getId()->toString(),
            'offset_ms' => $offset,
            'time_ms' => $offset,
            'observed_at' => '2026-12-01 10:00:00+00',
        ]);
    }

    /** @return list<list<mixed>> */
    private function positions(): array
    {
        return $this->observer->fetchAllNumeric('SELECT user_id, audiobook_id, time_ms FROM listening_positions');
    }
}
