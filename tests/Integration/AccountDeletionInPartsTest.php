<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Auth\Application\Command\User\DeleteUserCommand;
use App\Auth\Application\Command\User\EnableUserCommand;
use App\Auth\Application\Command\User\FinishAccountDeletionsCommand;
use App\Auth\Application\Exception\UserNotFoundException;
use App\Auth\Domain\Model\User;
use App\Auth\Domain\Repository\UserRepositoryInterface;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Tests\Fixtures\Auth\SignedDpopProof;
use App\Tests\Fixtures\Library\RacesTitleDeletion;
use App\Tests\Fixtures\QuickPassword;
use App\Tests\Fixtures\Shared\JobKernel;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The deletion of an account goes in several transactions. After the first nobody can use the account, others notice
 * nothing until the last, and whatever breaks off in between is finished.
 */
final class AccountDeletionInPartsTest extends TestCase
{
    use RacesTitleDeletion {
        setUp as private setUpRace;
        tearDown as private tearDownRace;
    }

    /** More than the first two parts of a table take. */
    private const int SONGS = 35;

    private JobKernel $deleting;

    /** @var array{id: string, public_id: string} */
    private array $library;

    /** @var list<string> */
    private array $songs = [];

    protected function setUp(): void
    {
        $this->setUpRace();
        $this->deleting = JobKernel::start(self::$raceDirectory . '/jobs', [MessageBusInterface::class]);
        $this->library = $this->library('music');
        $album = $this->insert('albums', ['library_id' => $this->library['id'], 'title' => 'Svantes viser', 'type' => 'album']);
        for ($number = 1; $number <= self::SONGS; ++$number) {
            $this->songs[] = $this->insert('songs', ['album_id' => $album['id'], 'title' => "Vise {$number}", 'path' => "/media/{$this->library['id']}/{$number}.flac", 'mime_type' => 'audio/flac'])['id'];
        }
        foreach ([$this->leaving, $this->staying] as $member) {
            $this->settle($member);
        }
        $this->connection->executeStatement("SET lock_timeout = '100ms'");
    }

    protected function tearDown(): void
    {
        if (isset($this->deleting)) {
            $this->deleting->shutdown();
        }
        $this->tearDownRace();
    }

    /** The sign-in has checked the password, and the refresh its token, when the first transaction commits. */
    #[TestWith(['a sign-in'])]
    #[TestWith(['a refresh'])]
    public function testWhatWaitsForTheFirstTransactionIsRefused(string $what): void
    {
        $member = $this->user($this->leaving);
        [$session, $key, $keyPath] = $this->signInWithExportedKey($member);
        $child = null;
        $this->inFirst(function () use (&$child, $what, $member, $keyPath, $session): void {
            $child = $what === 'a sign-in'
                ? $this->startChild('totp-login-race.php', [(string) $member->getEmail(), self::PASSWORD, ''])
                : $this->startChild('refresh-race.php', [$keyPath, 'refresh', $session['refreshToken']]);
            $this->awaitWaitOn($this->deleting->connection(), $child);
        }, function () use ($session, $key, $member): void {
            self::assertSame([true, 1], $this->observer()->fetchNumeric('SELECT disabled, (SELECT count(*) FROM oauth_access_tokens WHERE user_id = users.id AND revoked)::integer FROM users WHERE id = ?', [$this->leaving['id']]));
            self::assertSame(401, $this->send('GET', '/api/auth/me', $session['accessToken'], $key)->getStatusCode());
            $login = new SignedDpopProof();
            $answer = $this->send('POST', '/api/auth/login', json: ['email' => $member->getEmail(), 'password' => self::PASSWORD], headers: ['DPoP' => $login->createWithNonce('POST', self::ORIGIN . '/api/auth/login', $this->nonce())]);
            self::assertSame(401, $answer->getStatusCode(), (string) $answer->getContent());
        });

        $this->delete($this->leaving);

        self::assertNotNull($child);
        self::assertSame(401, $this->finish($child)['status']);
        $this->assertGone($this->leaving['id']);
    }

    /** Their access tokens are void before the request has done its work. */
    public function testASuperAdministratorWhoDeletesThemselvesGetsTheAnswer(): void
    {
        $this->observer()->executeStatement("UPDATE users SET roles = '[\"ROLE_USER\", \"ROLE_ADMIN\", \"ROLE_SUPER_ADMIN\"]' WHERE id IN (?, ?)", [$this->leaving['id'], $this->staying['id']]);
        $key = new SignedDpopProof();
        $session = $this->signIn($this->user($this->leaving), $key);

        $answer = $this->send('DELETE', "/api/admin/users/{$this->leaving['public_id']}", $session['accessToken'], $key);

        self::assertSame([204, ''], [$answer->getStatusCode(), $answer->getContent()]);
        $this->assertGone($this->leaving['id']);
    }

    public function testOthersSeeASharedPlaylistWithAllItsSongsUntilItGoes(): void
    {
        $playlist = $this->insert('playlists', ['user_id' => $this->leaving['id'], 'name' => 'Svantes viser']);
        $this->insert('playlist_collaborators', ['playlist_id' => $playlist['id'], 'user_id' => $this->staying['id'], 'role' => 'viewer']);
        foreach ($this->songs as $position => $song) {
            $this->insert('playlist_song', ['playlist_id' => $playlist['id'], 'song_id' => $song, 'position' => $position + 1]);
        }
        $key = new SignedDpopProof();
        $session = $this->signIn($this->user($this->staying), $key);
        $read = fn (): Response => $this->send('GET', "/api/playlists/{$playlist['public_id']}", $session['accessToken'], $key);
        $whole = (string) $read()->getContent();
        self::assertStringContainsString('Vise 35', $whole);
        $seen = 0;
        $this->deleting->beforeCommit(function () use ($read, $whole, &$seen): void {
            self::assertSame($whole, (string) $read()->getContent());
            ++$seen;
        });

        $this->delete($this->leaving);

        self::assertGreaterThan(5, $seen);
        self::assertSame(404, $read()->getStatusCode());
        $this->assertGone($this->leaving['id']);
    }

    public function testOthersSeeTheMemberLeaveThePartyAtOnce(): void
    {
        $party = $this->insert('party_sessions', ['host_user_id' => $this->staying['id'], 'kind' => 'jam', 'play_state' => 'stopped', 'max_members' => 10]);
        foreach ([$this->staying, $this->leaving] as $member) {
            $this->insert('party_participants', ['session_id' => $party['id'], 'user_id' => $member['id'], 'member_state' => 'following']);
        }
        $seen = null;
        $this->inFirst(static fn () => null, function () use (&$seen, $party): void {
            $seen = $this->observer()->fetchAllAssociative('SELECT user_id, left_reason FROM party_participants WHERE session_id = ? ORDER BY user_id', [$party['id']]);
        });

        $this->delete($this->leaving);

        self::assertSame(
            [['user_id' => $this->leaving['id'], 'left_reason' => 'account_deleted'], ['user_id' => $this->staying['id'], 'left_reason' => null]],
            $seen,
        );
        self::assertSame([$this->staying['id']], $this->observer()->fetchFirstColumn('SELECT user_id FROM party_participants WHERE session_id = ?', [$party['id']]));
    }

    /** A request that began before the deletion still stores a play while a part is open, and another changes one of the rows. */
    public function testAPlayThatIsBeingStoredHoldsUpNobodyAndGoesToo(): void
    {
        $play = fn (string $song): int|string => $this->connection->executeStatement(
            "INSERT INTO media_activities (id, public_id, user_id, activity_type, song_id, play_count, created_at, updated_at) VALUES (gen_random_uuid(), ?, ?, 'play', ?, 1, now(), now())",
            [new PublicId()->toString(), $this->leaving['id'], $song],
        );
        $stored = false;
        $writing = null;
        $this->deleting->beforeCommit(function () use ($play, &$stored): void {
            if (!$stored && $this->deleting->connection()->fetchOne('SELECT count(*) FROM media_activities WHERE user_id = ?', [$this->leaving['id']]) === 0) {
                $song = $this->insert('songs', ['album_id' => $this->observer()->fetchOne('SELECT album_id FROM songs WHERE id = ?', [$this->songs[0]]), 'title' => 'Mørk sang', 'path' => "/media/{$this->library['id']}/last.flac", 'mime_type' => 'audio/flac'])['id'];
                $play($song);
                $stored = true;
            }
        });
        $this->deleting->afterCommit(function () use (&$writing): void {
            // The part that waits for it lets go of everything after a quarter of a second and comes again.
            $writing ??= $this->startWrite("UPDATE media_activities SET play_count = play_count + 1 WHERE user_id = '{$this->leaving['id']}'");
        });

        $this->delete($this->leaving);

        self::assertTrue($stored);
        self::assertNotNull($writing);
        $this->assertAllComplete($writing);
        $this->assertGone($this->leaving['id']);
    }

    public function testASecondDeletionBesideTheFirstEndsWellToo(): void
    {
        $second = null;
        $this->inFirst(function () use (&$second): void {
            $second = $this->start(new DeleteUserCommand($this->leaving['public_id']), patient: false);
            $this->awaitWaitOn($this->deleting->connection(), $second);
        }, static fn () => null);

        $this->delete($this->leaving);

        self::assertNotNull($second);
        $this->assertAllComplete($second);
        $this->assertGone($this->leaving['id']);
    }

    /**
     * The process ends after the first, the second, … transaction, until a deletion comes to its end. The command goes on
     * with it, or an administrator who deletes the account again.
     */
    public function testADeletionThatBreaksOffAnywhereIsFinished(): void
    {
        for ($after = 1; ; ++$after) {
            $member = $this->member('Dirch Passer');
            $this->settle($member);
            $transactions = 0;
            $this->deleting->afterCommit(static function () use (&$transactions, $after): void {
                if (++$transactions === $after) {
                    throw new RuntimeException('The server is gone.');
                }
            });
            try {
                $this->delete($member);
                self::assertGreaterThan(8, $after, 'The deletion has several parts.');
                break;
            } catch (HandlerFailedException $failure) {
                self::assertStringContainsString('The server is gone.', $failure->getMessage());
            }
            if ($this->observer()->fetchOne('SELECT disabled FROM users WHERE id = ?', [$member['id']]) === false) {
                // It broke off behind the last transaction.
                break;
            }

            $this->bus()->dispatch(new FinishAccountDeletionsCommand());
            self::assertTrue($this->observer()->fetchOne('SELECT disabled FROM users WHERE id = ?', [$member['id']]), 'The command leaves a deletion alone that showed a sign of life.');
            $this->assertCannotBeEnabled($member['public_id']);
            $this->observer()->executeStatement("UPDATE users SET deletion_worked_at = now() - INTERVAL '3 minutes' WHERE id = ?", [$member['id']]);
            $this->bus()->dispatch($after % 2 === 0 ? new DeleteUserCommand($member['public_id']) : new FinishAccountDeletionsCommand());
            $this->assertGone($member['id']);
        }
        self::assertSame(1, $this->observer()->fetchOne('SELECT count(*) FROM users WHERE id = ?', [$this->staying['id']]));
        self::assertSame(self::SONGS, $this->observer()->fetchOne('SELECT count(*) FROM media_activities WHERE user_id = ?', [$this->staying['id']]), 'The rows of others stay.');
    }

    /** @param array{id: string, public_id: string} $member */
    private function delete(array $member): void
    {
        $this->deleting->service(MessageBusInterface::class)->dispatch(new DeleteUserCommand($member['public_id']));
    }

    /**
     * @param \Closure(): mixed $open  called before the first transaction commits
     * @param \Closure(): mixed $after called once it has committed
     */
    private function inFirst(\Closure $open, \Closure $after): void
    {
        $this->deleting->beforeCommit(function () use ($open): void {
            $this->deleting->beforeCommit(null);
            $open();
        });
        $this->deleting->afterCommit(function () use ($after): void {
            $this->deleting->afterCommit(null);
            $after();
        });
    }

    /**
     * Gives the member a password, the library, and rows in tables that go in parts and in others.
     *
     * @param array{id: string, public_id: string} $member
     */
    private function settle(array $member): void
    {
        $this->observer()->executeStatement('UPDATE users SET password = ?, email_verified_at = now() WHERE id = ?', [QuickPassword::hash(self::PASSWORD), $member['id']]);
        $this->insert('user_library_access', ['library_id' => $this->library['id'], 'user_id' => $member['id']]);
        foreach ($this->songs as $song) {
            $this->insert('media_activities', ['user_id' => $member['id'], 'song_id' => $song, 'activity_type' => 'play', 'play_count' => 1]);
        }
        foreach (array_slice($this->songs, 0, 3) as $song) {
            $this->insert('song_loves', ['user_id' => $member['id'], 'song_id' => $song]);
            $this->insert('song_ratings', ['user_id' => $member['id'], 'song_id' => $song, 'rating' => 5]);
            $this->insert('recommendations', ['user_id' => $member['id'], 'source_type' => 'song', 'source_id' => $song, 'target_type' => 'song', 'target_id' => $this->songs[4], 'origin' => 'member']);
        }
        $this->insert('devices', ['user_id' => $member['id'], 'device_id' => Uuid::v4()->toString(), 'name' => 'Phone']);
    }

    /** @param array{id: string, public_id: string} $member */
    private function user(array $member): User
    {
        $users = $this->kernel->getContainer()->get('oauth.acceptance.users');
        self::assertInstanceOf(UserRepositoryInterface::class, $users);

        return $users->findByUuid(Uuid::fromString($member['id'])) ?? self::fail('The member exists.');
    }

    private function assertCannotBeEnabled(string $publicId): void
    {
        try {
            $this->bus()->dispatch(new EnableUserCommand($publicId));
            self::fail('The account does not come back.');
        } catch (HandlerFailedException $failure) {
            self::assertCount(1, $failure->getWrappedExceptions(UserNotFoundException::class));
        }
    }

    /**
     * Runs the statement in a session of its own, which commits after 0.6 seconds, and returns once it holds its rows.
     *
     * @return array{process: resource, output: resource, application: string}
     */
    private function startWrite(string $statement): array
    {
        $application = 'account_write_' . bin2hex(random_bytes(6));
        $output = tmpfile();
        self::assertIsResource($output);
        $process = proc_open(
            [PHP_BINARY, dirname(__DIR__) . '/Fixtures/Shared/lock-wait-child.php', 'public', $application, json_encode([$statement, 'SELECT pg_sleep(0.6)'], JSON_THROW_ON_ERROR)],
            [0 => ['file', '/dev/null', 'r'], 1 => $output, 2 => $output],
            $pipes,
        );
        self::assertIsResource($process);
        $child = ['process' => $process, 'output' => $output, 'application' => $application];
        while ($this->observer()->fetchOne("SELECT 1 FROM pg_stat_activity WHERE application_name = ? AND wait_event = 'PgSleep'", [$application]) === false) {
            self::assertTrue(proc_get_status($process)['running'], 'The child holds its rows: ' . $this->outputOf($child));
            usleep(1000);
        }

        return $child;
    }

    /** No table with a foreign key to the accounts has a row of the member. */
    private function assertGone(string $member): void
    {
        $left = [];
        foreach ($this->observer()->fetchAllKeyValue("SELECT conrelid::regclass::text || '.' || attname, conrelid::regclass::text FROM pg_constraint JOIN pg_attribute ON attrelid = conrelid AND attnum = conkey[1] WHERE contype = 'f' AND confrelid = 'users'::regclass") as $column => $table) {
            if ($this->observer()->fetchOne("SELECT 1 FROM {$table} WHERE {$column} = ? LIMIT 1", [$member]) !== false) {
                $left[] = $column;
            }
        }
        self::assertSame([], $left);
        self::assertFalse($this->observer()->fetchOne('SELECT 1 FROM users WHERE id = ?', [$member]));
    }

    /**
     * Starts one of the Auth race children with this test's client IP.
     *
     * @param list<string> $arguments the script's arguments after the client IP
     *
     * @return array{process: resource, output: resource, application: string}
     */
    private function startChild(string $script, array $arguments): array
    {
        $application = 'account_deletion_race_' . bin2hex(random_bytes(6));
        $output = tmpfile();
        self::assertIsResource($output);
        $process = proc_open(
            [PHP_BINARY, dirname(__DIR__) . '/Fixtures/Auth/' . $script, self::$raceDirectory, $application, $this->ip, ...$arguments],
            [0 => ['file', '/dev/null', 'r'], 1 => $output, 2 => $output],
            $pipes,
        );
        self::assertIsResource($process);

        return ['process' => $process, 'output' => $output, 'application' => $application];
    }
}
