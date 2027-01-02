<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Activity\Application\Command\RecordVideoProgressCommand;
use App\Activity\Application\Command\SetWatchedCommand;
use App\Activity\Application\Command\VideoProgressAction;
use App\Auth\Domain\Model\User;
use App\Auth\Domain\Repository\UserRepositoryInterface;
use App\Catalog\Application\Port\PlayableMediaReadInterface;
use App\Catalog\Infrastructure\Doctrine\Repository\PeopleReadRepository;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use App\Tests\Fixtures\Auth\SessionRequestRaces;
use App\Tests\Fixtures\Catalog\SeriesOnDisk;
use App\Tests\Fixtures\QuickPassword;
use App\Tests\Fixtures\Shared\BlockedLockWait;
use App\Tests\Fixtures\Shared\JobKernel;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * Two files hold the first episode of a series, and the import took one of them for an episode of its own, because its
 * name has another number. The match merges the two episodes while a member writes about the one that goes.
 */
final class EpisodeMergeRaceTest extends TestCase
{
    use SessionRequestRaces;

    private User $member;
    private SeriesOnDisk $series;
    private JobKernel $worker;
    private string $directory;

    /** @var array{id: string, publicId: string, video: string, videoId: string} */
    private array $kept;

    /** @var array{id: string, publicId: string, video: string, videoId: string} */
    private array $merged;

    /** @var array{process: resource, output: resource, application: string}|null */
    private ?array $child = null;

    public static function tearDownAfterClass(): void
    {
        self::removeRaceDirectory();
        parent::tearDownAfterClass();
    }

    protected function setUp(): void
    {
        $this->bootRaceKernel();
        $this->directory = self::$raceDirectory . '/worker';
        $this->worker = JobKernel::start($this->directory, [...SeriesOnDisk::SERVICES, PeopleReadRepository::class, PlayableMediaReadInterface::class]);
        $id = Uuid::v7()->toString();
        $this->observer()->executeStatement(
            "INSERT INTO users (id, public_id, name, email, password, email_verified_at, created_at, updated_at) VALUES (?, ?, 'Ove Sprogøe', ?, ?, now(), now(), now())",
            [$id, new PublicId()->toString(), bin2hex(random_bytes(8)) . '@baander.app', QuickPassword::hash(self::PASSWORD)],
        );
        $users = $this->kernel->getContainer()->get('oauth.acceptance.users');
        self::assertInstanceOf(UserRepositoryInterface::class, $users);
        $this->member = $users->findByUuid(Uuid::fromString($id)) ?? self::fail('The member exists.');
        $this->series = SeriesOnDisk::insert($this->observer());
        $this->kept = $this->series->episode('Matador S01E01.mkv', 1);
        $this->merged = $this->series->episode('Matador - 1.mkv', null, absolute: 1);
        $this->observer()->executeStatement('INSERT INTO user_library_access (user_id, library_id) VALUES (?, ?)', [$id, $this->series->library->toString()]);
    }

    protected function tearDown(): void
    {
        if ($this->child !== null && is_resource($this->child['process'])) {
            proc_terminate($this->child['process'], 9);
            proc_close($this->child['process']);
        }
        while (isset($this->connection) && $this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }
        if (isset($this->series)) {
            $this->series->delete();
        }
        if (isset($this->member)) {
            $this->observer()->executeStatement('DELETE FROM users WHERE id = ?', [$this->member->getId()->toString()]);
        }
        if (isset($this->worker)) {
            $this->worker->shutdown();
        }
        $this->shutDownRaceKernel();
        parent::tearDown();
    }

    #[TestWith(['POST', '/api/activity/videos/{video}/progress'])]
    #[TestWith(['PUT', '/api/activity/watched/episode/{episode}'])]
    public function testAWriteThatMeetsTheMergeLandsOnTheEpisodeThatStays(string $method, string $path): void
    {
        [$session, , $key] = $this->signInWithExportedKey($this->member);
        $body = $method === 'PUT' ? ['watched' => true] : [
            'titleKind' => 'episode', 'titleId' => $this->merged['publicId'], 'positionSeconds' => 990, 'action' => 'end', 'reportedAt' => gmdate(DATE_RFC3339),
        ];
        $path = strtr($path, ['{video}' => $this->merged['video'], '{episode}' => $this->merged['publicId']]);
        $this->worker->beforeCommit(function () use ($session, $key, $method, $path, $body): void {
            if ($this->child === null) {
                $this->child = $this->startSessionRequest($key, $session['accessToken'], $method, $path, $body);
                self::assertSame('advisory', $this->awaitWaitOn($this->worker->connection(), $this->child), 'The write waits before it locks a row.');
            }
        });

        self::assertTrue($this->series->match($this->worker, SeriesOnDisk::metadata(2)));

        self::assertNotNull($this->child);
        $answer = $this->finish($this->child);
        self::assertSame(200, $answer['status'], json_encode($answer, JSON_THROW_ON_ERROR));
        self::assertSame([$this->kept['id']], $this->marks());
        self::assertSame(1, $this->observer()->fetchOne('SELECT count(*) FROM tv_episodes WHERE series_id = ? AND episode_number = 1', [$this->series->id->toString()]));
    }

    public function testTheMergeTakesAMarkAlongThatIsNotCommittedYet(): void
    {
        $this->connection->beginTransaction();
        $this->bus()->dispatch(new SetWatchedCommand($this->member->getId(), 'episode', PublicId::fromString($this->merged['publicId']), true));
        self::assertSame([], $this->marks());

        $this->child = $this->series->startMatch($this->directory, 2);
        $this->awaitWaitOn($this->connection, $this->child);
        $this->connection->commit();

        self::assertSame(['matched' => true], $this->printed());
        self::assertSame([$this->kept['id']], $this->marks());
    }

    /** One write can be about two episodes, such as the one that ends and the next one. */
    public function testAWriteAboutTwoEpisodesOfWhichBothMergeEndsBeforeTheMatch(): void
    {
        $this->series->episode('Matador S01E02.mkv', 2);
        $later = $this->series->episode('Matador - 2.mkv', null, absolute: 2);
        self::assertGreaterThan($this->merged['id'], $later['id']);
        $report = fn (array $episode): mixed => $this->bus()->dispatch(new RecordVideoProgressCommand(
            $this->member->getId(),
            PublicId::fromString($episode['video']),
            'episode',
            PublicId::fromString($episode['publicId']),
            300.0,
            VideoProgressAction::Progress,
            new DateTimeImmutable(),
        ));
        $this->connection->beginTransaction();
        // The match would take them in the order of their IDs.
        $report($later);
        $this->child = $this->series->startMatch($this->directory, 2);
        $this->awaitWaitOn($this->connection, $this->child);
        $report($this->merged);
        $this->connection->commit();

        self::assertSame(['matched' => true], $this->printed());
        self::assertSame(
            [1, 2],
            $this->observer()->fetchFirstColumn('SELECT episode.episode_number FROM resume_positions position JOIN tv_episodes episode ON episode.id = position.origin_episode_id WHERE position.user_id = ? ORDER BY 1', [$this->member->getId()->toString()]),
        );
    }

    /** A player that opened the episode before the merge does not know its new ID. */
    public function testAPlayerGoesOnUnderTheFormerId(): void
    {
        self::assertTrue($this->series->match($this->worker, SeriesOnDisk::metadata(2)));
        self::assertFalse($this->observer()->fetchOne('SELECT id FROM tv_episodes WHERE id = ?', [$this->merged['id']]));

        $this->bus()->dispatch(new RecordVideoProgressCommand(
            $this->member->getId(),
            PublicId::fromString($this->merged['video']),
            'episode',
            PublicId::fromString($this->merged['publicId']),
            300.0,
            VideoProgressAction::Progress,
            new DateTimeImmutable(),
        ));

        self::assertSame(
            [300.0, $this->kept['id']],
            $this->observer()->fetchNumeric('SELECT position_seconds, origin_episode_id FROM resume_positions WHERE user_id = ?', [$this->member->getId()->toString()]),
        );
        $former = PublicId::fromString($this->merged['publicId']);
        $library = LibraryReadScope::restricted([$this->series->library]);
        self::assertSame($this->kept['publicId'], $this->worker->service(PeopleReadRepository::class)->episodeDetail($former, $library)['publicId'] ?? null);
        $file = $this->worker->service(PlayableMediaReadInterface::class)->episode($former, PublicId::fromString($this->merged['video']), $library);
        self::assertSame($this->merged['videoId'], $file?->id->toString());
    }

    public function testTheFormerIdOpensNothingToAMemberWithoutAccess(): void
    {
        self::assertTrue($this->series->match($this->worker, SeriesOnDisk::metadata(2)));
        $this->observer()->executeStatement('DELETE FROM user_library_access WHERE user_id = ?', [$this->member->getId()->toString()]);
        [$session, $key] = $this->signInWithExportedKey($this->member);
        $progress = ['titleKind' => 'episode', 'titleId' => $this->merged['publicId'], 'positionSeconds' => 300, 'action' => 'progress', 'reportedAt' => gmdate(DATE_RFC3339)];

        foreach ([['POST', "/api/activity/videos/{$this->merged['video']}/progress", $progress], ['PUT', "/api/activity/watched/episode/{$this->merged['publicId']}", ['watched' => true]]] as [$method, $path, $body]) {
            self::assertSame(404, $this->send($method, $path, $session['accessToken'], $key, $body)->getStatusCode(), $path);
        }
        $former = PublicId::fromString($this->merged['publicId']);
        foreach ([LibraryReadScope::none(), LibraryReadScope::restricted([Uuid::v7()])] as $scope) {
            self::assertNull($this->worker->service(PeopleReadRepository::class)->episodeDetail($former, $scope));
            self::assertNull($this->worker->service(PlayableMediaReadInterface::class)->episode($former, null, $scope));
        }
        self::assertSame([], $this->marks());
        self::assertSame(0, $this->observer()->fetchOne('SELECT count(*) FROM resume_positions WHERE user_id = ?', [$this->member->getId()->toString()]));
    }

    /** Progress locks the position before the mark, and a mark the other way round. */
    public function testTwoDevicesOfAMemberTakeTurns(): void
    {
        [$session, , $key] = $this->signInWithExportedKey($this->member);
        $this->connection->beginTransaction();
        $this->bus()->dispatch(new RecordVideoProgressCommand(
            $this->member->getId(),
            PublicId::fromString($this->kept['video']),
            'episode',
            PublicId::fromString($this->kept['publicId']),
            990.0,
            VideoProgressAction::End,
            new DateTimeImmutable('-1 second'),
        ));

        $this->child = $this->startSessionRequest($key, $session['accessToken'], 'PUT', "/api/activity/watched/episode/{$this->kept['publicId']}", ['watched' => false]);
        $waitsOn = $this->awaitWaitOn($this->connection, $this->child);
        $this->connection->commit();

        self::assertSame('advisory', $waitsOn, 'The second write waits before it locks a row.');
        self::assertSame(200, $this->finish($this->child)['status']);
        self::assertSame([], $this->marks());
    }

    /** @return list<string> the episodes that the member has watched */
    private function marks(): array
    {
        return $this->observer()->fetchFirstColumn('SELECT episode_id FROM watched_marks WHERE user_id = ?', [$this->member->getId()->toString()]);
    }

    /** @return array<string, mixed> what the child printed */
    private function printed(): array
    {
        self::assertNotNull($this->child);
        $deadline = microtime(true) + BlockedLockWait::LONGEST_SECONDS;
        while (proc_get_status($this->child['process'])['running'] && microtime(true) < $deadline) {
            usleep(5000);
        }
        rewind($this->child['output']);
        $output = (string) stream_get_contents($this->child['output']);

        return json_decode($output, true) ?? self::fail($output);
    }
}
