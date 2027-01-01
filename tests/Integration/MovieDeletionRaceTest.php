<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Activity\Infrastructure\Doctrine\Repository\ResumePositionRepository;
use App\Auth\Application\Command\User\DeleteUserCommand;
use App\Catalog\Application\Command\Movie\DeleteMovieCommand;
use App\Download\Domain\Model\DownloadEstimate;
use App\Download\Domain\Model\DownloadSelection;
use App\Download\Domain\Model\EstimateRequest;
use App\Download\Domain\Model\RateMode;
use App\Download\Domain\Model\SourcePin;
use App\Download\Infrastructure\Doctrine\DownloadEstimateRepository;
use App\Library\Application\Command\DeleteLibraryCommand;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Tests\Fixtures\Library\RacesTitleDeletion;
use App\Transcode\Application\DTO\DiscMenu\DiscMenuSessionClaim;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A movie's deletion takes the accounts, then the parties, collections and downloads that hold the movie, then the
 * movie and its files, and only then members' rows of them. Each test makes it meet another writer between two locks of
 * that writer, and both complete without a deadlock.
 */
final class MovieDeletionRaceTest extends TestCase
{
    use RacesTitleDeletion {
        setUp as private setUpRace;
    }

    /** @var array{id: string, public_id: string} */
    private array $library;

    /** @var array{id: string, public_id: string} */
    private array $movie;

    /** @var array{id: string, public_id: string} */
    private array $video;

    protected function setUp(): void
    {
        $this->setUpRace();
        $this->library = $this->library('movie');
        $this->movie = $this->insert('movies', ['library_id' => $this->library['id'], 'title' => 'Babettes gæstebud']);
        $this->video = $this->insert('videos', ['path' => '/media/babette.mkv', 'hash' => bin2hex(random_bytes(8))]);
        $this->insert('movie_video', ['movie_id' => $this->movie['id'], 'video_id' => $this->video['id']]);
    }

    /** The cascade of the account reaches the love before the collection, and that of the movie the collection first. */
    public function testAnAccountDeletion(): void
    {
        $this->insert('movie_loves', ['movie_id' => $this->movie['id'], 'user_id' => $this->leaving['id']]);
        $this->collection($this->leaving['id']);
        $this->holdAPositionOfTheStayingMember();
        $deletion = $this->start(new DeleteMovieCommand($this->movie['public_id']));
        $this->assertWaitsAt('resume_positions', $deletion);

        $departure = $this->start(new DeleteUserCommand($this->leaving['public_id']));
        $this->assertWaitsAt('advisory', $departure, 'The account deletion waits before it holds a row of the member.');
        $this->gate->rollBack();

        $this->assertAllComplete($deletion, $departure);
        self::assertFalse($this->observer()->fetchOne('SELECT 1 FROM users WHERE id = ?', [$this->leaving['id']]));
        $this->assertMovieIsGone();
    }

    public function testTheDeletionOfItsLibrary(): void
    {
        $this->collection($this->leaving['id']);
        $this->holdAPositionOfTheStayingMember();
        $deletion = $this->start(new DeleteMovieCommand($this->movie['public_id']));
        $this->assertWaitsAt('resume_positions', $deletion);

        $library = $this->start(new DeleteLibraryCommand($this->library['public_id']));
        $this->assertWaitsAt('personal_movie_collections', $library);
        $this->gate->rollBack();

        $this->assertAllComplete($deletion, $library);
        $this->assertMovieIsGone();
    }

    /** @return iterable<string, array{string}> */
    public static function deletions(): iterable
    {
        yield 'the movie' => ['movie'];
        yield 'its library' => ['library'];
    }

    /** The file goes with the second movie, which has to see that the first is gone. */
    public function testTheDeletionOfAnotherMovieWithItsFile(): void
    {
        $copy = $this->insert('movies', ['library_id' => $this->library['id'], 'title' => 'Babettes gæstebud']);
        $this->insert('movie_video', ['movie_id' => $copy['id'], 'video_id' => $this->video['id']]);
        $key = (string) random_int(1, PHP_INT_MAX);
        $this->gate->executeQuery('SELECT pg_advisory_lock(CAST(? AS bigint))', [$key])->free();
        $deletion = $this->start(new DeleteMovieCommand($this->movie['public_id']), $key);
        $this->assertWaitsAt('advisory', $deletion, 'The first deletion has not committed.');

        $another = $this->start(new DeleteMovieCommand($copy['public_id']));
        $this->assertWaitsAt('videos', $another);
        $this->gate->executeQuery('SELECT pg_advisory_unlock_all()')->free();

        $this->assertAllComplete($deletion, $another);
        $this->assertMovieIsGone();
    }

    /** As PartyTimelines stores a turn: a played item and then an added one. */
    #[DataProvider('deletions')]
    public function testAPartyTurnThatQueuesItsFileAgain(string $deleted): void
    {
        $party = $this->insert('party_sessions', ['host_user_id' => $this->leaving['id'], 'kind' => 'watch_party', 'play_state' => 'stopped']);
        $item = ['session_id' => $party['id'], 'media_kind' => 'video', 'video_id' => $this->video['id']];
        $played = $this->insert('party_items', $item + ['position' => 1, 'state' => 'queued']);
        $this->writer->beginTransaction();
        $this->writer->executeStatement('SELECT 1 FROM party_sessions WHERE id = ? FOR UPDATE', [$party['id']]);
        $this->writer->executeStatement("UPDATE party_items SET state = 'played' WHERE id = ?", [$played['id']]);

        $deletion = $this->start($this->deletionOf($deleted));
        $this->assertWaitsAt('party_sessions', $deletion);
        $this->writer->insert('party_items', $item + [
            'id' => Uuid::v7()->toString(), 'public_id' => new PublicId()->toString(), 'position' => 2, 'state' => 'queued', 'title' => 'Babettes gæstebud', 'added_at' => 'now',
        ]);
        $this->writer->commit();

        $this->assertAllComplete($deletion);
        $this->assertMovieIsGone();
    }

    /** As DownloadEstimator asks for one: the member's other estimates are held when it stores the new one. */
    #[DataProvider('deletions')]
    public function testAnEstimateOfAnotherQuality(string $deleted): void
    {
        $member = Uuid::fromString($this->leaving['id']);
        $estimates = new DownloadEstimateRepository($this->entityManager());
        $request = new EstimateRequest(
            new SourcePin('sha256:' . str_repeat('ef', 32), 4096, 1_765_000_000),
            DownloadSelection::converted('720p', 'h264', RateMode::Quality, 3, [1]),
            'vmaf_v1.0.16_3d0h',
        );
        $estimates->add(DownloadEstimate::request($member, Uuid::fromString($this->video['id']), 'sample', 'first ' . $this->video['id'], $request));
        $connection = $this->entityManager()->getConnection();
        $connection->beginTransaction();
        self::assertCount(1, $estimates->lockOwnedBy($member));

        $deletion = $this->start($this->deletionOf($deleted));
        $this->assertWaitsAt('download_estimates', $deletion);
        $estimates->add(DownloadEstimate::request($member, Uuid::fromString($this->video['id']), 'sample', 'second ' . $this->video['id'], $request));
        $connection->commit();

        $this->assertAllComplete($deletion);
        $this->assertMovieIsGone();
    }

    /** As a media worker reports progress: it holds the runtime row and then changes the session and the job. */
    #[DataProvider('deletions')]
    public function testAMediaWorkerThatEncodesItsFile(string $deleted): void
    {
        $job = $this->insert('transcode_jobs', ['video_id' => $this->video['id'], 'owner_user_id' => $this->leaving['id'], 'quality_tier_name' => '1080p', 'request_id' => 'request']);
        $session = $this->insert('transcode_sessions', ['user_id' => $this->leaving['id'], 'job_id' => $job['id'], 'video_id' => $this->video['id']]);
        $this->insert('transcode_runtime_state', ['job_id' => $job['id'], 'session_id' => $session['id'], 'request_id' => 'request', 'outcome' => 'accepted', 'desired_revision' => 1, 'generation' => 1]);
        $this->writer->beginTransaction();
        $this->writer->executeStatement('SELECT 1 FROM transcode_runtime_state WHERE job_id = ? FOR UPDATE', [$job['id']]);

        $deletion = $this->start($this->deletionOf($deleted));
        $this->assertWaitsAt('transcode_runtime_state', $deletion);
        $this->writer->executeStatement("UPDATE transcode_sessions SET state = 'active' WHERE id = ?", [$session['id']]);
        $this->writer->executeStatement("UPDATE transcode_jobs SET status = 'running' WHERE id = ?", [$job['id']]);
        $this->writer->commit();

        $this->assertAllComplete($deletion);
        $this->assertMovieIsGone();
    }

    /** The end of a menu changes its row twice, and the second change checks the foreign key to the file again. */
    #[DataProvider('deletions')]
    public function testTheEndOfADiscMenuOnItsFile(string $deleted): void
    {
        $menu = ['video_id' => $this->video['id'], 'video_public_id' => $this->video['public_id'], 'status' => 'menu', 'lease_expires_at' => 'tomorrow', 'state' => '{}'];
        $earlier = $this->insert('disc_menu_sessions', $menu + ['owner_user_id' => $this->staying['id'], 'client_id' => Uuid::v4()->toString(), 'claim_token' => 'earlier']);
        $ending = $this->insert('disc_menu_sessions', $menu + ['owner_user_id' => $this->leaving['id'], 'client_id' => Uuid::v4()->toString(), 'claim_token' => 'ending']);
        $this->hold('disc_menu_sessions', 'id = ?', $earlier['id']);
        $deletion = $this->start($this->deletionOf($deleted));
        $this->assertWaitsAt('disc_menu_sessions', $deletion);

        $end = $this->start(new DiscMenuSessionClaim(Uuid::fromString($ending['id']), 'ending', Uuid::fromString($this->leaving['id']), PublicId::fromString($this->video['public_id'])));
        $this->assertWaitsAt('videos', $end);
        $this->gate->rollBack();

        $this->assertAllComplete($deletion, $end);
        $this->assertMovieIsGone();
    }

    /** A mark clears the positions in the files of a title, in one the member has begun and in one they have not. */
    public function testAMarkOfAnotherTitleWithTheSameFiles(): void
    {
        $second = $this->insert('videos', ['path' => '/media/babette-2.mkv', 'hash' => bin2hex(random_bytes(8))]);
        $this->insert('movie_video', ['movie_id' => $this->movie['id'], 'video_id' => $second['id']]);
        $copy = $this->insert('movies', ['library_id' => $this->library('movie')['id'], 'title' => 'Babettes gæstebud']);
        foreach ([$this->video, $second] as $video) {
            $this->insert('movie_video', ['movie_id' => $copy['id'], 'video_id' => $video['id']]);
        }
        $this->insert('resume_positions', ['user_id' => $this->leaving['id'], 'video_id' => $this->video['id'], 'position_seconds' => 40, 'origin_movie_id' => $this->movie['id']]);
        $positions = new ResumePositionRepository($this->writer);
        $clear = fn (array $video) => $positions->clear(Uuid::fromString($this->leaving['id']), [Uuid::fromString($video['id'])], new DateTimeImmutable());
        $this->writer->beginTransaction();
        $clear($this->video);

        $deletion = $this->start(new DeleteMovieCommand($this->movie['public_id']));
        $this->assertWaitsAt('resume_positions', $deletion);
        $clear($second);
        $this->writer->commit();

        $this->assertAllComplete($deletion);
        self::assertFalse($this->observer()->fetchOne('SELECT 1 FROM movies WHERE id = ?', [$this->movie['id']]));
        self::assertSame(2, $this->observer()->fetchOne('SELECT count(*) FROM videos WHERE id IN (?, ?)', [$this->video['id'], $second['id']]), 'The other movie keeps its files.');
    }

    private function deletionOf(string $deleted): DeleteMovieCommand|DeleteLibraryCommand
    {
        return $deleted === 'movie' ? new DeleteMovieCommand($this->movie['public_id']) : new DeleteLibraryCommand($this->library['public_id']);
    }

    private function collection(string $member): void
    {
        $collection = $this->insert('personal_movie_collections', ['user_id' => $member, 'name' => 'Danske klassikere', 'revision' => 1]);
        $this->insert('personal_movie_collection_items', ['collection_id' => $collection['id'], 'movie_id' => $this->movie['id'], 'position' => 0]);
    }

    private function holdAPositionOfTheStayingMember(): void
    {
        $this->insert('resume_positions', ['user_id' => $this->staying['id'], 'video_id' => $this->video['id'], 'position_seconds' => 40, 'origin_movie_id' => $this->movie['id']]);
        $this->hold('resume_positions', 'user_id = ?', $this->staying['id']);
    }

    private function assertMovieIsGone(): void
    {
        self::assertSame(
            ['movie' => false, 'video' => false],
            [
                'movie' => $this->observer()->fetchOne('SELECT 1 FROM movies WHERE id = ?', [$this->movie['id']]),
                'video' => $this->observer()->fetchOne('SELECT 1 FROM videos WHERE id = ?', [$this->video['id']]),
            ],
        );
    }
}
