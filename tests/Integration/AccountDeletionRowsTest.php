<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Auth\Application\Command\User\DeleteUserCommand;
use App\Auth\Application\Port\SubsonicCredentialAdministrationInterface;
use App\Auth\Domain\Model\User;
use App\Auth\Domain\Repository\UserRepositoryInterface;
use App\Shared\Application\Exception\NotFoundException;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Infrastructure\Doctrine\MemberRows;
use App\Tests\Fixtures\Library\RacesTitleDeletion;
use App\Tests\Fixtures\Shared\JobKernel;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

/** Which accounts are taken up, and which rows of an account a part takes, in which order. */
final class AccountDeletionRowsTest extends TestCase
{
    use RacesTitleDeletion;

    private const int IDLE_SECONDS = 120;

    public function testTheDeletionThatWasLeftAloneForLongestComesFirstAndEachOneOnce(): void
    {
        $this->leaveAlone($this->leaving, 200);
        $this->leaveAlone($this->staying, 300);
        $working = $this->member('Dirch Passer');
        $this->leaveAlone($working, 60);

        self::assertSame([$this->staying['id'], $this->leaving['id'], null], [$this->takeUp(), $this->takeUp(), $this->takeUp()]);
    }

    /** Another run holds the first one until its statement has committed. */
    public function testAnAccountThatIsBeingTakenUpHoldsUpNobody(): void
    {
        $this->leaveAlone($this->leaving, 200);
        $this->leaveAlone($this->staying, 300);
        $this->hold('users', 'id = ?', $this->staying['id']);
        $this->connection->executeStatement("SET lock_timeout = '1s'");

        self::assertSame([$this->leaving['id'], null], [$this->takeUp(), $this->takeUp()]);
    }

    public function testAMarkedAccountGetsNoSubsonicPassword(): void
    {
        $kernel = JobKernel::start(self::$raceDirectory . '-subsonic', [SubsonicCredentialAdministrationInterface::class]);
        $passwords = $kernel->service(SubsonicCredentialAdministrationInterface::class);
        try {
            self::assertSame($this->staying['id'], $passwords->setPassword($this->staying['public_id'], 'svantes-viser-1972')['userId']->toString());
            $this->leaveAlone($this->leaving, 60);
            $this->expectException(NotFoundException::class);

            $passwords->setPassword($this->leaving['public_id'], 'svantes-viser-1972');
        } finally {
            $kernel->shutdown();
            new Filesystem()->remove(self::$raceDirectory . '-subsonic');
        }
    }

    public function testAPartTakesNoMoreRowsThanItIsAskedFor(): void
    {
        $songs = $this->lovedSongs(7);
        $rows = new MemberRows($this->connection, 'song_loves', 'song_id');
        $left = [];
        do {
            $delete = $this->connection->transactional(function () use ($rows): ?\Closure {
                $delete = $rows->lockSome(Uuid::fromString($this->leaving['id']), 3);
                $delete?->__invoke();

                return $delete;
            });
            $left[] = count($this->loved());
        } while ($delete !== null);

        self::assertCount(7, $songs);
        self::assertSame([4, 1, 0, 0], $left);
    }

    /** A merge of two songs locks the loves of both in the order of their IDs. */
    public function testAPartLocksItsRowsInTheOrderInWhichOthersDo(): void
    {
        $songs = $this->lovedSongs(4);
        // The first one is the last in the table then.
        $this->observer()->executeStatement('UPDATE song_loves SET loved_at = now() WHERE song_id = ?', [$songs[0]]);
        $this->hold('song_loves', 'song_id = ?', $songs[0]);

        $deletion = $this->start(new DeleteUserCommand($this->leaving['public_id']));
        $this->assertWaitsAt('song_loves', $deletion);

        self::assertSame(
            array_slice($songs, 1),
            $this->gate->fetchFirstColumn('SELECT song_id FROM song_loves WHERE user_id = ? AND song_id <> ? ORDER BY song_id FOR UPDATE SKIP LOCKED', [$this->leaving['id'], $songs[0]]),
        );
        $this->gate->rollBack();
        $this->assertAllComplete($deletion);
    }

    /** @param array{id: string, public_id: string} $member an account whose deletion gave its last sign of life so long ago */
    private function leaveAlone(array $member, int $seconds): void
    {
        $this->observer()->executeStatement(
            "UPDATE users SET disabled = TRUE, deletion_began_at = now() - INTERVAL '1 hour', deletion_worked_at = now() - ? * INTERVAL '1 second' WHERE id = ?",
            [$seconds, $member['id']],
        );
    }

    private function takeUp(): ?string
    {
        $users = $this->kernel->getContainer()->get('oauth.acceptance.users');
        self::assertInstanceOf(UserRepositoryInterface::class, $users);

        return $users->takeUpDeletion(self::IDLE_SECONDS) |> (static fn (?User $user): ?string => $user?->getId()->toString());
    }

    /** @return list<string> the IDs of the songs, in their order */
    private function lovedSongs(int $count): array
    {
        $library = $this->library('music');
        $album = $this->insert('albums', ['library_id' => $library['id'], 'title' => 'Svantes viser', 'type' => 'album']);
        $songs = [];
        for ($number = 1; $number <= $count; ++$number) {
            $songs[] = $song = $this->insert('songs', ['album_id' => $album['id'], 'title' => "Vise {$number}", 'path' => "/media/{$library['id']}/{$number}.flac", 'mime_type' => 'audio/flac'])['id'];
            $this->insert('song_loves', ['user_id' => $this->leaving['id'], 'song_id' => $song]);
        }

        return $songs;
    }

    /** @return list<string> */
    private function loved(): array
    {
        return $this->observer()->fetchFirstColumn('SELECT song_id FROM song_loves WHERE user_id = ?', [$this->leaving['id']]);
    }
}
