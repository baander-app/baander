<?php

declare(strict_types=1);

namespace App\Tests\Functional\Playlist\Infrastructure\Doctrine\Repository;

use App\Auth\Infrastructure\Doctrine\Entity\UserEntity;
use App\Catalog\Infrastructure\Doctrine\Entity\AlbumEntity;
use App\Catalog\Infrastructure\Doctrine\Entity\SongEntity;
use App\Library\Infrastructure\Doctrine\Entity\LibraryEntity;
use App\Media\Infrastructure\Doctrine\Entity\ImageEntity;
use App\Playlist\Domain\ReadModel\PlaylistCover;
use App\Playlist\Domain\Repository\PlaylistRepositoryInterface;
use App\Playlist\Infrastructure\Doctrine\Entity\PlaylistEntity;
use App\Playlist\Infrastructure\Doctrine\Entity\PlaylistSongEntity;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use App\Tests\Functional\TestCase;

/** A playlist is shown with the covers of the first different albums among the songs that its viewer sees. */
final class PlaylistCoversTest extends TestCase
{
    private UserEntity $owner;
    private LibraryEntity $library;
    private LibraryEntity $other;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = new UserEntity(new PublicId(), 'Owner', 'owner@baander.app', 'hash');
        $this->library = new LibraryEntity('Music', 'music', '/music', 'music', 'local');
        $this->other = new LibraryEntity('Other', 'other', '/other', 'music', 'local');
        foreach ([$this->owner, $this->library, $this->other] as $entity) {
            $this->entityManager->persist($entity);
        }
    }

    public function testTheFirstFourDifferentAlbumsInTheOrderOfTheirSongsGiveTheCovers(): void
    {
        $covers = array_map($this->cover(...), range(0, 5));
        $albums = array_map($this->album(...), $covers);
        $bare = $this->album(null);
        $this->playlist('Many', $albums[3], $bare, $albums[3], $albums[0], $albums[5], $albums[0], $albums[1], $albums[2]);
        $this->playlist('Few', $bare, $albums[4], $albums[4]);
        $this->playlist('No cover', $bare);
        $this->playlist('No song');

        $this->assertSame([
            'Few' => [$covers[4]],
            'Many' => [$covers[3], $covers[0], $covers[5], $covers[1]],
            'No cover' => [],
            'No song' => [],
        ], $this->coversBy(LibraryReadScope::unrestricted(), $covers));
    }

    public function testTwoAlbumsWithOneImageGiveItOnce(): void
    {
        $shared = $this->cover(0);
        $own = $this->cover(1);
        $this->playlist('Twins', $this->album($shared), $this->album($shared), $this->album($own));

        $this->assertSame(['Twins' => [$shared, $own]], $this->coversBy(LibraryReadScope::unrestricted(), [$shared, $own]));
    }

    public function testCoversBehindTheFirstHundredSongsAreFound(): void
    {
        $covers = array_map($this->cover(...), range(0, 4));
        [$first, $second, $third, $fourth, $fifth] = array_map($this->album(...), $covers);
        $this->playlist('Late', $first, ...array_fill(0, 120, $this->album(null)), ...[$second, $first, $third]);
        $this->playlist('Long', ...array_fill(0, 99, $first), ...[$second, $third, $fourth, $fifth]);

        $this->assertSame([
            'Late' => [$covers[0], $covers[1], $covers[2]],
            'Long' => [$covers[0], $covers[1], $covers[2], $covers[3]],
        ], $this->coversBy(LibraryReadScope::unrestricted(), $covers));
    }

    public function testACoverComesOnlyFromASongThatTheViewerSees(): void
    {
        $hidden = $this->cover(0);
        $visible = $this->cover(1);
        $playlist = $this->playlist('Mixed', $this->album($hidden, $this->other), $this->album($visible));

        $this->assertSame(['Mixed' => [$visible]], $this->coversBy(LibraryReadScope::restricted([$this->library->getId()]), [$hidden, $visible]));
        $this->assertSame(['Mixed' => [$hidden, $visible]], $this->coversBy(LibraryReadScope::unrestricted(), [$hidden, $visible]));
        $this->assertSame(['Mixed' => []], $this->coversBy(LibraryReadScope::none(), [$hidden, $visible]));

        $single = $this->repository()->findRead($playlist->getId(), LibraryReadScope::restricted([$this->library->getId()]));
        $this->assertEquals([new PlaylistCover($visible->getPublicId()->toString(), 'hash-1')], $single?->getCovers());
    }

    public function testTheCoversFollowTheOrderAndTheRemovalOfSongs(): void
    {
        $covers = [$this->cover(0), $this->cover(1), $this->cover(2)];
        $playlist = $this->playlist('Moving', ...array_map($this->album(...), $covers));
        $repository = $this->repository();
        $read = $repository->findWithSongs($playlist->getId());
        $this->assertNotNull($read);

        [$first, , $third] = array_map(static fn ($song) => $song->getSongId(), $read->getSongs());
        $read->setSongs([$third, $first]);
        $repository->save($read);

        $this->assertSame(['Moving' => [$covers[2], $covers[0]]], $this->coversBy(LibraryReadScope::unrestricted(), $covers));
    }

    /**
     * @param list<ImageEntity> $known
     *
     * @return array<string, list<ImageEntity|null>> by the playlist's name
     */
    private function coversBy(LibraryReadScope $scope, array $known): array
    {
        $byPublicId = [];
        foreach ($known as $image) {
            $byPublicId[$image->getPublicId()->toString()] = $image;
        }
        $covers = [];
        foreach ($this->repository()->findReadByUser($this->owner->getId(), $scope, 100, 0) as $view) {
            $covers[$view->getName()] = array_map(
                static fn (PlaylistCover $cover): ?ImageEntity => $byPublicId[$cover->imagePublicId] ?? null,
                $view->getCovers(),
            );
        }

        return $covers;
    }

    /** What a test has built is stored first. */
    private function repository(): PlaylistRepositoryInterface
    {
        $this->entityManager->flush();

        return static::getContainer()->get(PlaylistRepositoryInterface::class);
    }

    private function cover(int $number): ImageEntity
    {
        $image = new ImageEntity("/covers/$number.webp", 'webp', 'image/webp', new PublicId(), 32, 2, 2, 'album');
        $image->setBlurhash("hash-$number");
        $this->entityManager->persist($image);

        return $image;
    }

    private function album(?ImageEntity $cover, ?LibraryEntity $library = null): AlbumEntity
    {
        $album = new AlbumEntity(new PublicId(), $library ?? $this->library, 'Album', 'album');
        $album->setCoverImage($cover);
        $this->entityManager->persist($album);

        return $album;
    }

    /** With one new song of each album, in this order. */
    private function playlist(string $name, AlbumEntity ...$albums): PlaylistEntity
    {
        $playlist = new PlaylistEntity(new PublicId(), $this->owner, $name);
        $this->entityManager->persist($playlist);
        foreach (array_values($albums) as $position => $album) {
            $song = new SongEntity(new PublicId(), $album, 'Song', '/music/' . new PublicId()->toString() . '.flac', 1, 'audio/flac');
            $this->entityManager->persist($song);
            $this->entityManager->persist(new PlaylistSongEntity($playlist, $song->getId(), $position));
        }

        return $playlist;
    }
}
