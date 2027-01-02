<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Auth\Application\Port\SubsonicCredentialCipherInterface;
use App\Auth\Domain\Model\AppKey;
use App\Auth\Domain\Model\AppKeySecret;
use App\Auth\Infrastructure\Doctrine\Entity\AppKeyEntity;
use App\Library\Domain\ValueObject\LibraryType;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Infrastructure\EventListener\ExceptionSubscriber;
use App\Tests\Fixtures\Swoole\CoroutineProbe;
use App\Tests\Fixtures\Swoole\OverlappingRequestsKernel;
use App\Tests\Fixtures\Transcode\WebWorkerWithTwoConnections;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;

/**
 * The Subsonic API writes by GET. A music app that sends such a request again repeats what the first one committed, so
 * the answer to a wait past its limit asks for that only while the request has changed nothing.
 */
final class SubsonicRepeatTest extends TestCase
{
    /** @use WebWorkerWithTwoConnections<OverlappingRequestsKernel> */
    use WebWorkerWithTwoConnections {
        tearDown as private closeWebWorker;
    }

    private Connection $other;
    private AppKeySecret $secret;

    protected function tearDown(): void
    {
        if (isset($this->other)) {
            $this->other->close();
        }
        $this->closeWebWorker();
    }

    private function kernel(string $directory, string $databaseUrl): OverlappingRequestsKernel
    {
        return new OverlappingRequestsKernel($directory, $databaseUrl);
    }

    public function testARatingThatWaitedIsToBeSentAgainThoughTheUseOfTheKeyWasRecorded(): void
    {
        [$song] = $this->songs('Lille sommerfugl');
        $this->connection()->executeStatement('INSERT INTO song_ratings (song_id, user_id, rating, rated_at) VALUES (?, ?, 1, clock_timestamp())', [$song['id'], $this->memberId()]);
        $this->hold('SELECT 1 FROM song_ratings WHERE song_id = ? FOR UPDATE', $song['id']);

        $answer = $this->ask('setRating', ['id' => $song['publicId'], 'rating' => '5']);

        self::assertNotNull($this->connection()->fetchOne('SELECT last_used_at FROM app_keys WHERE user_id = ?', [$this->memberId()]), 'The use of the key is committed.');
        self::assertSame(['status' => 503, 'retryAfter' => '5', 'reason' => null], $answer);
    }

    public function testAScrobbleThatCountedOnePlayAndWaitedForTheNextIsNotToBeSentAgain(): void
    {
        [$played, $held] = $this->songs('Lille sommerfugl', 'To lys på et bord');
        $this->connection()->executeStatement(
            "INSERT INTO media_activities (id, public_id, user_id, activity_type, song_id, play_count, created_at, updated_at) VALUES (?, ?, ?, 'play', ?, 1, clock_timestamp(), clock_timestamp())",
            [Uuid::v7()->toString(), new PublicId()->toString(), $this->memberId(), $held['id']],
        );
        $this->hold('SELECT 1 FROM media_activities WHERE song_id = ? FOR UPDATE', $held['id']);

        $answer = $this->ask('scrobble', ['id' => [$played['publicId'], $held['publicId']]]);

        self::assertSame(1, $this->plays($played['id']), 'The first play is committed.');
        self::assertSame(1, $this->plays($held['id']));
        self::assertSame(['status' => 503, 'retryAfter' => null, 'reason' => ExceptionSubscriber::PARTLY_DONE], $answer);
    }

    private function connection(): Connection
    {
        return $this->manager->getConnection();
    }

    private function memberId(): string
    {
        return $this->member->getId()->toString();
    }

    private function plays(string $song): int
    {
        return (int) $this->connection()->fetchOne('SELECT play_count FROM media_activities WHERE song_id = ? AND user_id = ?', [$song, $this->memberId()]);
    }

    /** Locks a row in a second session until the test ends. */
    private function hold(string $query, string $parameter): void
    {
        $this->other = DriverManager::getConnection($this->connection()->getParams());
        $this->other->beginTransaction();
        self::assertSame(1, $this->other->fetchOne($query, [$parameter]));
    }

    /**
     * Songs of one album that the member may play, and an app key of theirs.
     *
     * @return list<array{id: string, publicId: string}>
     */
    private function songs(string ...$titles): array
    {
        $this->openLibrary(LibraryType::Music);
        $this->secret = AppKeySecret::generate();
        $cipher = $this->service('test.' . SubsonicCredentialCipherInterface::class, SubsonicCredentialCipherInterface::class);
        $sealed = $this->secret->toString() |> $cipher->seal(...);
        $this->manager->persist(new AppKeyEntity(AppKey::create($this->member->getId(), 'Phone', $this->secret->hash(), $sealed, new DateTimeImmutable())));
        $this->manager->flush();

        $album = Uuid::v7()->toString();
        $this->connection()->executeStatement(
            "INSERT INTO albums (id, public_id, library_id, title, type, created_at, updated_at) VALUES (?, ?, ?, 'Viser', 'album', clock_timestamp(), clock_timestamp())",
            [$album, new PublicId()->toString(), $this->library->getId()->toString()],
        );

        return array_map(function (string $title) use ($album): array {
            $song = ['id' => Uuid::v7()->toString(), 'publicId' => new PublicId()->toString()];
            $this->connection()->executeStatement(
                "INSERT INTO songs (id, public_id, album_id, title, path, size, mime_type, created_at, updated_at) VALUES (?, ?, ?, ?, ?, 1000000, 'audio/flac', clock_timestamp(), clock_timestamp())",
                [$song['id'], $song['publicId'], $album, $title, $this->directory . '/library/' . $song['id'] . '.flac'],
            );

            return $song;
        }, array_values($titles));
    }

    /**
     * @param array<string, string|list<string>> $parameters
     * @return array{status: int, retryAfter: ?string, reason: ?string}
     */
    private function ask(string $method, array $parameters): array
    {
        // An app sends a parameter with several values by repeating its name, without brackets.
        $query = http_build_query(['apiKey' => $this->secret->toString(), 'c' => 'Phone', 'v' => '1.16.1', 'f' => 'json', ...$parameters]);
        $probe = CoroutineProbe::create([
            dirname(__DIR__) . '/Fixtures/Swoole/subsonic-request.php',
            $this->directory,
            "/rest/{$method}?" . (string) preg_replace('/%5B\d+%5D=/', '=', $query),
        ]);
        $probe->setTimeout(180);
        $probe->run();
        self::assertTrue($probe->isSuccessful(), $probe->getOutput() . $probe->getErrorOutput());

        return json_decode($probe->getOutput(), true, flags: JSON_THROW_ON_ERROR);
    }
}
