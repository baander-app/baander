<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Activity\Domain\Model\WatchedMark;
use App\Activity\Infrastructure\Doctrine\Repository\ResumePositionRepository;
use App\Activity\Infrastructure\Doctrine\Repository\WatchedMarkRepository;
use App\Catalog\Infrastructure\Doctrine\Entity\MovieEntity;
use App\Catalog\Infrastructure\Doctrine\Entity\MovieVideoEntity;
use App\Catalog\Infrastructure\Doctrine\Entity\VideoEntity;
use App\Library\Infrastructure\Doctrine\Entity\LibraryEntity;
use App\Library\Infrastructure\Doctrine\Entity\UserLibraryAccessEntity;
use App\Session\Application\Port\PlaybackOperation;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Tests\Fixtures\Session\PlaybackPersistenceScenarios;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

final class PlaybackStoppedMediaTransferTest extends TestCase
{
    use PlaybackPersistenceScenarios;

    public function testRevokedStoppedTitleTransfersEmptyBeforeLoadingAnAuthorizedRow(): void
    {
        $owner = $this->createUser();
        [$oldLibrary, $oldMovie, $oldVideo] = $this->movie($owner, 'old');
        [, $nextMovie, $nextVideo] = $this->movie($owner, 'next');
        $connection = $this->manager->getConnection();
        $connection->transactional(function () use ($connection, $owner, $oldVideo, $oldMovie): void {
            new ResumePositionRepository($connection)->record($owner, $oldVideo->getId(), 25.0, new DateTimeImmutable('-1 minute'), true);
            new WatchedMarkRepository($connection, $this->manager)->save(WatchedMark::movie($owner, $oldMovie->getId()));
        });
        $service = $this->coordinator();
        $source = $this->endpoint($service, $owner, ['capabilities' => ['video']]);
        $receiver = $this->endpoint($service, $owner, ['capabilities' => ['video']]);
        $loaded = $service->execute($owner, PlaybackOperation::Control, [
            'requestId' => new Uuid()->toString(), 'expectedRevision' => 0, 'action' => 'load',
            'media' => $this->selection($oldMovie, $oldVideo), 'position' => 25.0, 'desiredState' => 'playing',
        ]);
        $service->execute($owner, PlaybackOperation::Transfer, [
            'requestId' => new Uuid()->toString(), 'expectedRevision' => $loaded['revision'], 'targetIncarnationId' => $source['incarnationId'],
        ]);
        $this->answer($service, $owner, $source, 'prepared');
        $started = $this->answer($service, $owner, $source, 'started', 25.0);
        $this->controlFrom($service, $owner, $source, $started['revision'], 'stop');
        $stopped = $this->answer($service, $owner, $source, 'stopped');
        $connection->delete('user_library_access', ['user_id' => $owner->toString(), 'library_id' => $oldLibrary->getId()->toString()]);
        $service->execute($owner, PlaybackOperation::Transfer, [
            'requestId' => new Uuid()->toString(), 'expectedRevision' => $stopped['revision'], 'targetIncarnationId' => $receiver['incarnationId'],
        ]);
        $prepare = $this->pending($service, $owner, $receiver)['commands'][0];
        self::assertNull($prepare['payload']['media']);
        self::assertSame('stopped', $prepare['payload']['desiredState']);
        $this->ack($service, $owner, $receiver, $prepare, 'prepared');
        $quiesce = $this->pending($service, $owner, $source)['commands'][0];
        self::assertNull($quiesce['payload']['media']);
        $this->ack($service, $owner, $source, $quiesce, 'quiesced', 25.0);
        $start = $this->pending($service, $owner, $receiver)['commands'][0];
        self::assertNull($start['payload']['media']);
        $local = $this->ack($service, $owner, $receiver, $start, 'started', 25.0);
        self::assertSame($receiver['incarnationId'], $local['activeIncarnationId']);
        self::assertSame('stopped', $local['desiredState']);
        self::assertNull($local['media']);
        $this->controlFrom($service, $owner, $receiver, $local['revision'], 'load', [
            'media' => $this->selection($nextMovie, $nextVideo), 'position' => 60.0, 'desiredState' => 'playing',
        ]);
        $playing = $this->answer($service, $owner, $receiver, 'applied', 60.0);
        self::assertSame($receiver['incarnationId'], $playing['activeIncarnationId']);
        self::assertSame($nextVideo->getPublicId()->toString(), $playing['media']['publicId']);
        self::assertSame(60.0, $playing['position']);
        self::assertSame(25.0, (float) $this->observer->fetchOne('SELECT position_seconds FROM resume_positions WHERE user_id = ? AND video_id = ?', [$owner->toString(), $oldVideo->getId()->toString()]));
        self::assertSame(1, (int) $this->observer->fetchOne('SELECT count(*) FROM watched_marks WHERE user_id = ? AND movie_id = ?', [$owner->toString(), $oldMovie->getId()->toString()]));
    }

    /** @return array{LibraryEntity,MovieEntity,VideoEntity} */
    private function movie(Uuid $owner, string $name): array
    {
        $library = new LibraryEntity($name, $name, '/media/baander.app/' . $name, 'movies', 'local');
        $movie = new MovieEntity(new PublicId(), $library, $name);
        $video = new VideoEntity(new PublicId(), '/media/baander.app/' . $name . '/feature.mkv', $name . '-revision');
        foreach ([$library, $movie, $video, new MovieVideoEntity($movie, $video), new UserLibraryAccessEntity($owner, $library, new DateTimeImmutable())] as $entity) {
            $this->manager->persist($entity);
        }
        $this->manager->flush();
        return [$library, $movie, $video];
    }

    /** @return array{kind:string,publicId:string,viewing:array{titleKind:string,titleId:string}} */
    private function selection(MovieEntity $movie, VideoEntity $video): array
    {
        return ['kind' => 'video', 'publicId' => $video->getPublicId()->toString(), 'viewing' => ['titleKind' => 'movie', 'titleId' => $movie->getPublicId()->toString()]];
    }
}
