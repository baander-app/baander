<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Catalog\Infrastructure\Doctrine\Entity\AlbumEntity;
use App\Catalog\Infrastructure\Doctrine\Entity\MovieEntity;
use App\Catalog\Infrastructure\Doctrine\Entity\MovieVideoEntity;
use App\Catalog\Infrastructure\Doctrine\Entity\SongEntity;
use App\Catalog\Infrastructure\Doctrine\Entity\VideoEntity;
use App\Library\Infrastructure\Doctrine\Entity\LibraryEntity;
use App\Library\Infrastructure\Doctrine\Entity\UserLibraryAccessEntity;
use App\Media\Application\Port\PlaybackMediaUnavailable;
use App\Session\Application\Port\PlaybackOperation;
use App\Session\Application\Service\PlaybackCoordinator;
use App\Shared\Application\Exception\ConflictException;
use App\Shared\Application\Exception\InvalidInputException;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Tests\Fixtures\Session\PlaybackPersistenceScenarios;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** A transfer that brings a title starts it at its target, and the session keeps what it holds until the target plays it. */
final class PlaybackTitleTransferTest extends TestCase
{
    use PlaybackPersistenceScenarios;

    private const array TV = ['kind' => 'tv', 'name' => 'Living room TV'];
    private const array PHONE = ['kind' => 'mobile', 'name' => 'Pocket phone'];

    public function testAFilmStartsOnTheTvWhileTheDeviceThatPlayedIsOnlyAskedAboutItsMusic(): void
    {
        $owner = $this->createUser();
        [$songs, $film] = $this->titles($owner);
        $service = $this->coordinator();
        $sender = $this->endpoint($service, $owner, self::PHONE);
        $desktop = $this->endpoint($service, $owner);
        $tv = $this->endpoint($service, $owner, self::TV);
        $music = $this->playingMusic($service, $owner, $desktop, $songs);

        $request = $this->start($tv, $music['revision'], ['media' => $film, 'position' => 600.0]);
        $asked = $service->execute($owner, PlaybackOperation::Transfer, $request);

        self::assertSame($desktop['incarnationId'], $asked['transfer']['sourceIncarnationId']);
        self::assertSame(600.0, $asked['transfer']['position']);
        self::assertSame($this->held($music), $this->held($asked));
        $prepare = $this->pending($service, $owner, $tv)['commands'][0];
        self::assertEquals(['prepare', $film, $songs, 1, 'playing'], $this->ordered($prepare));
        self::assertSame(600.0, (float) $prepare['payload']['position']);
        $this->ack($service, $owner, $tv, $prepare, 'prepared');

        $quiesce = $this->pending($service, $owner, $desktop)['commands'][0];
        self::assertEquals(['quiesce', $music['media'], $songs, 1, 'playing'], $this->ordered($quiesce));
        $quiesced = $this->ack($service, $owner, $desktop, $quiesce, 'quiesced', 50.0);
        self::assertSame($music['media'], $quiesced['media']);
        self::assertSame(50.0, $quiesced['position']);

        $start = $this->pending($service, $owner, $tv)['commands'][0];
        self::assertEquals(['start', $film, $songs, 1, 'playing'], $this->ordered($start));
        self::assertSame(600.0, (float) $start['payload']['position']);
        self::assertSame([], $this->pending($service, $owner, $sender)['commands']);
        $playing = $this->ack($service, $owner, $tv, $start, 'started');

        self::assertNull($playing['transfer']);
        self::assertSame($tv['incarnationId'], $playing['activeIncarnationId']);
        self::assertSame([$film, 600.0, 'playing', 'playing'], [$playing['media'], $playing['position'], $playing['desiredState'], $playing['observedState']]);
        // A film leaves the music queue in place, and it is a viewing of its own.
        self::assertSame($songs, $playing['queue']);
        self::assertNotNull($playing['viewing']['generation']);
        self::assertNotSame($music['viewing']['generation'], $playing['viewing']['generation']);
        self::assertSame(['observed_state' => 'playing', 'position' => 600.0], array_intersect_key($this->incarnation($tv['incarnationId']), ['observed_state' => true, 'position' => true]));
        self::assertSame('committed', $service->execute($owner, PlaybackOperation::Transfer, $request)['transferResult']['state']);
    }

    /** @return iterable<string,array{bool,string}> */
    public static function refusals(): iterable
    {
        yield 'another device plays, and nobody accepts at the TV' => [false, 'declined_at_destination'];
        yield 'the TV plays already, and nobody accepts' => [true, 'declined_at_destination'];
        yield 'the TV plays already and is busy' => [true, 'destination_busy'];
    }

    #[DataProvider('refusals')]
    public function testARefusedTitleLeavesTheSessionAsItWasAndTheSenderIsToldWhy(bool $tvPlays, string $reason): void
    {
        $owner = $this->createUser();
        [$songs, $film] = $this->titles($owner);
        $service = $this->coordinator();
        $phone = $this->endpoint($service, $owner, self::PHONE);
        $tv = $this->endpoint($service, $owner, self::TV);
        $music = $this->playingMusic($service, $owner, $tvPlays ? $tv : $phone, $songs);

        $request = $this->start($tv, $music['revision'], ['media' => $film]);
        $service->execute($owner, PlaybackOperation::Transfer, $request);
        $refused = $this->answer($service, $owner, $tv, 'rejected', rejectionReason: $reason);

        self::assertNull($refused['transfer']);
        self::assertSame($this->held($music), $this->held($refused));
        self::assertSame($music['viewing'], $refused['viewing']);
        self::assertSame([], $this->unanswered($owner));
        $read = $service->execute($owner, PlaybackOperation::Transfer, $request)['transferResult'];
        self::assertSame(['failed', $reason], [$read['state'], $read['rejectionReason']]);
    }

    public function testTheRunnerItselfIsAskedBeforeItReplacesWhatItPlays(): void
    {
        $owner = $this->createUser();
        [$songs, $film] = $this->titles($owner);
        $service = $this->coordinator();
        $tv = $this->endpoint($service, $owner, self::TV);
        $music = $this->playingMusic($service, $owner, $tv, $songs);

        $asked = $service->execute($owner, PlaybackOperation::Transfer, $this->start($tv, $music['revision'], ['media' => $film]));
        self::assertSame(['preparing', null], [$asked['transfer']['state'], $asked['transfer']['sourceIncarnationId']]);
        self::assertSame($this->held($music), $this->held($asked));
        $this->answer($service, $owner, $tv, 'prepared');
        $playing = $this->answer($service, $owner, $tv, 'started');

        self::assertSame($tv['incarnationId'], $playing['activeIncarnationId']);
        // Other media without a position begins at its start, as after a load.
        self::assertSame([$film, 0.0, 'playing'], [$playing['media'], $playing['position'], $playing['observedState']]);
    }

    public function testAnAlbumStartsOnThePhoneBesideAPausedDesktopAndCanMoveOn(): void
    {
        $owner = $this->createUser();
        [$songs] = $this->titles($owner);
        $service = $this->coordinator();
        $desktop = $this->endpoint($service, $owner);
        $phone = $this->endpoint($service, $owner, self::PHONE);
        $music = $this->playingMusic($service, $owner, $desktop, [$songs[0]]);
        $this->controlFrom($service, $owner, $desktop, $music['revision'], 'pause');
        $paused = $this->answer($service, $owner, $desktop, 'paused', 43.0);

        $service->execute($owner, PlaybackOperation::Transfer, $this->start($phone, $paused['revision'], [
            'media' => ['kind' => 'song', 'publicId' => $songs[2]], 'queue' => [$songs[1], $songs[2]], 'currentTrackIndex' => 1, 'position' => 0,
        ]));
        $this->answer($service, $owner, $phone, 'prepared');
        $this->answer($service, $owner, $desktop, 'quiesced', 43.0);
        $playing = $this->answer($service, $owner, $phone, 'started');

        self::assertSame($phone['incarnationId'], $playing['activeIncarnationId']);
        self::assertSame([$songs[2], [$songs[1], $songs[2]], 1, 0.0], [$playing['media']['publicId'], $playing['queue'], $playing['currentTrackIndex'], $playing['position']]);

        $moving = $service->execute($owner, PlaybackOperation::Transfer, $this->start($desktop, $playing['revision'], []));
        self::assertSame($phone['incarnationId'], $moving['transfer']['sourceIncarnationId']);
        $this->answer($service, $owner, $desktop, 'prepared');
        $this->answer($service, $owner, $phone, 'quiesced', 20.0);
        $moved = $this->answer($service, $owner, $desktop, 'started');
        self::assertSame([$desktop['incarnationId'], $songs[2], 20.0], [$moved['activeIncarnationId'], $moved['media']['publicId'], $moved['position']]);
    }

    public function testATitleThatWasNeverConfirmedLeavesTheEarlierOnePausedOnceTheTargetHasStopped(): void
    {
        $owner = $this->createUser();
        [$songs, $film] = $this->titles($owner);
        $service = $this->coordinator();
        $phone = $this->endpoint($service, $owner, self::PHONE);
        $tv = $this->endpoint($service, $owner, self::TV);
        $music = $this->playingMusic($service, $owner, $phone, $songs);
        $service->execute($owner, PlaybackOperation::Transfer, $this->start($tv, $music['revision'], ['media' => $film, 'position' => 600.0]));
        $this->answer($service, $owner, $tv, 'prepared');
        $this->answer($service, $owner, $phone, 'quiesced', 50.0);
        self::assertSame('start', $this->pending($service, $owner, $tv)['commands'][0]['type']);
        $this->expireTransfer($owner);
        self::assertSame('uncertain', $service->execute($owner, PlaybackOperation::Snapshot, [])['transfer']['state']);

        $stopped = $this->answer($service, $owner, $tv, 'stopped');

        self::assertNull($stopped['transfer']);
        self::assertSame([$phone['incarnationId'], $music['media'], 50.0, 'paused'], [$stopped['activeIncarnationId'], $stopped['media'], $stopped['position'], $stopped['desiredState']]);
    }

    /** @return iterable<string,array{bool}> */
    public static function ways(): iterable
    {
        yield 'it reports its close' => [true];
        yield 'its page is loaded again' => [false];
    }

    #[DataProvider('ways')]
    public function testARunnerThatGoesAwayWhileItPreparesATitleLeavesItsMusicPaused(bool $closes): void
    {
        $owner = $this->createUser();
        [$songs, $film] = $this->titles($owner);
        $service = $this->coordinator();
        $registration = $this->tabOnAPage($owner, self::TV);
        $tv = $service->execute($owner, PlaybackOperation::Endpoint, $registration)['endpoint'];
        $music = $this->playingMusic($service, $owner, $tv, $songs);
        $asked = $service->execute($owner, PlaybackOperation::Transfer, $this->start($tv, $music['revision'], ['media' => $film]));

        $left = $closes
            ? $service->execute($owner, PlaybackOperation::Close, ['incarnationId' => $tv['incarnationId'], 'checkpoint' => [
                'revision' => $asked['revision'], 'media' => $asked['media'], 'currentTrackIndex' => $asked['currentTrackIndex'], 'position' => 97.25,
            ]], $tv['capability'])
            : $this->reload($service, $owner, $registration);

        self::assertNull($left['transfer']);
        self::assertNull($left['activeIncarnationId']);
        self::assertSame([$music['media'], 'paused', 'paused'], [$left['media'], $left['desiredState'], $left['observedState']]);
        self::assertSame($closes ? 97.25 : $music['position'], $left['position']);
    }

    public function testATitleThatTheTargetOrTheMemberCannotPlayIsRefusedBeforeAnythingChanges(): void
    {
        $owner = $this->createUser();
        [$songs, $film] = $this->titles($owner);
        [$foreignSongs, $foreignFilm] = $this->titles($this->createUser());
        $service = $this->coordinator();
        $phone = $this->endpoint($service, $owner, self::PHONE);
        $tv = $this->endpoint($service, $owner, self::TV);
        $speaker = $this->endpoint($service, $owner, ['capabilities' => ['song']]);
        $music = $this->playingMusic($service, $owner, $phone, $songs);
        $before = $this->committed($owner);
        $song = ['kind' => 'song', 'publicId' => $songs[0]];

        foreach ([
            [$speaker, ['media' => $film], ConflictException::class],
            [$tv, ['media' => $foreignFilm], PlaybackMediaUnavailable::class],
            [$tv, ['media' => ['kind' => 'song', 'publicId' => $foreignSongs[0]]], PlaybackMediaUnavailable::class],
            [$tv, ['media' => $song, 'queue' => [$songs[0], $foreignSongs[0]], 'currentTrackIndex' => 0], PlaybackMediaUnavailable::class],
            [$tv, ['media' => $song, 'queue' => [$songs[0]], 'currentTrackIndex' => 1], InvalidInputException::class],
            [$tv, ['media' => $song, 'desiredState' => 'stopped'], InvalidInputException::class],
            [$tv, ['position' => 5.0], InvalidInputException::class],
            [$tv, ['queue' => [$songs[0]]], InvalidInputException::class],
        ] as [$target, $title, $refusal]) {
            $refused = null;
            try {
                $service->execute($owner, PlaybackOperation::Transfer, $this->start($target, $music['revision'], $title));
            } catch (\Throwable $error) {
                $refused = $error;
            }
            self::assertInstanceOf($refusal, $refused, json_encode($title, JSON_THROW_ON_ERROR));
            self::assertSame($before, $this->committed($owner));
        }
    }

    /**
     * @param array<string,mixed> $target
     * @param array<string,mixed> $title
     * @return array<string,mixed>
     */
    private function start(array $target, int $revision, array $title): array
    {
        return ['requestId' => new Uuid()->toString(), 'expectedRevision' => $revision, 'targetIncarnationId' => $target['incarnationId']] + $title;
    }

    /**
     * The device plays the songs, the second one when there are several, and has reported 42.5 s.
     *
     * @param array<string,mixed> $runner
     * @param list<string> $songs
     * @return array<string,mixed>
     */
    private function playingMusic(PlaybackCoordinator $service, Uuid $owner, array $runner, array $songs): array
    {
        $index = min(1, count($songs) - 1);
        $loaded = $service->execute($owner, PlaybackOperation::Control, ['requestId' => new Uuid()->toString(), 'expectedRevision' => 0, 'action' => 'load',
            'media' => ['kind' => 'song', 'publicId' => $songs[$index]], 'queue' => $songs, 'currentTrackIndex' => $index, 'desiredState' => 'playing']);
        $service->execute($owner, PlaybackOperation::Transfer, $this->start($runner, $loaded['revision'], []));
        $this->answer($service, $owner, $runner, 'prepared');
        $started = $this->answer($service, $owner, $runner, 'started');
        return $service->execute($owner, PlaybackOperation::Observe, ['incarnationId' => $runner['incarnationId'], 'expectedRevision' => $started['revision'],
            'observedState' => 'playing', 'position' => 42.5], $runner['capability']);
    }

    /**
     * What a session holds and who plays it.
     *
     * @param array<string,mixed> $snapshot
     * @return array<string,mixed>
     */
    private function held(array $snapshot): array
    {
        return array_intersect_key($snapshot, array_flip(['media', 'queue', 'currentTrackIndex', 'position', 'desiredState', 'observedState', 'activeIncarnationId']));
    }

    /**
     * @param array<string,mixed> $command
     * @return array{string,?array<string,mixed>,list<string>,int,string}
     */
    private function ordered(array $command): array
    {
        $payload = $command['payload'];
        return [$command['type'], $payload['media'], $payload['queue'], $payload['currentTrackIndex'], $payload['desiredState']];
    }

    /** @return array{list<string>,array{kind:string,publicId:string,viewing:array{titleKind:string,titleId:string}}} Three songs and a film of a library that the member sees. */
    private function titles(Uuid $owner): array
    {
        $name = 'titles-' . new Uuid()->toString();
        $library = new LibraryEntity($name, $name, '/media/baander.app/' . $name, 'movies', 'local');
        $album = new AlbumEntity(new PublicId(), $library, 'Arrival', 'album');
        $songs = array_map(
            static fn(int $track): SongEntity => new SongEntity(new PublicId(), $album, 'Song ' . $track, '/media/baander.app/' . $name . '/' . $track . '.flac', 1, 'audio/flac'),
            [1, 2, 3],
        );
        $movie = new MovieEntity(new PublicId(), $library, 'Heat');
        $video = new VideoEntity(new PublicId(), '/media/baander.app/' . $name . '/feature.mkv', $name . '-revision');
        foreach ([$library, $album, ...$songs, $movie, $video, new MovieVideoEntity($movie, $video), new UserLibraryAccessEntity($owner, $library, new DateTimeImmutable())] as $entity) {
            $this->manager->persist($entity);
        }
        $this->manager->flush();
        return [
            array_map(static fn(SongEntity $song): string => $song->getPublicId()->toString(), $songs),
            ['kind' => 'video', 'publicId' => $video->getPublicId()->toString(), 'viewing' => ['titleKind' => 'movie', 'titleId' => $movie->getPublicId()->toString()]],
        ];
    }
}
