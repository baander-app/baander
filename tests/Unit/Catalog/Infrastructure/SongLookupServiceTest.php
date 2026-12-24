<?php

declare(strict_types=1);

namespace App\Tests\Unit\Catalog\Infrastructure;

use App\Catalog\Application\Port\SongLyricSignature;
use App\Catalog\Domain\Model\Album;
use App\Catalog\Domain\Model\Song;
use App\Catalog\Domain\Repository\AlbumRepositoryInterface;
use App\Catalog\Domain\Repository\SongRepositoryInterface;
use App\Catalog\Infrastructure\SongLookupService;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;

final class SongLookupServiceTest extends TestCase
{
    public function testResolvesOnlyTheVisibleSongIdForAPublicIdUnderTheScope(): void
    {
        $publicId = new PublicId();
        $scope = LibraryReadScope::restricted([Uuid::v7()]);
        $song = Song::create(Uuid::v7(), 'Visible', '/visible.flac', 1, 'audio/flac');
        $songs = $this->createMock(SongRepositoryInterface::class);
        $songs->expects($this->exactly(2))->method('findVisibleByPublicId')
            ->with($publicId, $scope)
            ->willReturnOnConsecutiveCalls($song, null);
        $lookup = new SongLookupService($songs, $this->createStub(AlbumRepositoryInterface::class), $this->createStub(Connection::class));

        self::assertSame($song->getId(), $lookup->findVisibleSongId($publicId, $scope));
        self::assertNull($lookup->findVisibleSongId($publicId, $scope));
    }

    public function testLyricSignatureCarriesTitlePrimaryArtistAlbumTitleAndDuration(): void
    {
        $album = Album::create(Uuid::v7(), 'The Album', 'album');
        $song = Song::create($album->getId(), 'The Song', '/song.flac', 1, 'audio/flac', length: 233.5);
        $songs = $this->createStub(SongRepositoryInterface::class);
        $songs->method('findByUuid')->willReturnCallback(static fn (Uuid $id): ?Song => $id->equals($song->getId()) ? $song : null);
        $songs->method('getArtistNameForSong')->willReturn('The Artist');
        $albums = $this->createMock(AlbumRepositoryInterface::class);
        $albums->expects($this->once())->method('findByUuid')->with($album->getId())->willReturn($album);
        $lookup = new SongLookupService($songs, $albums, $this->createStub(Connection::class));

        self::assertEquals(new SongLyricSignature('The Song', 'The Artist', 'The Album', 233.5), $lookup->findLyricSignature($song->getId()));
        self::assertNull($lookup->findLyricSignature(Uuid::v7()));
    }

    public function testLyricSignatureKeepsMissingArtistAlbumAndDurationAsNull(): void
    {
        $song = Song::create(Uuid::v7(), 'Bare', '/bare.flac', 1, 'audio/flac');
        $songs = $this->createStub(SongRepositoryInterface::class);
        $songs->method('findByUuid')->willReturn($song);
        $songs->method('getArtistNameForSong')->willReturn(null);
        $albums = $this->createStub(AlbumRepositoryInterface::class);
        $albums->method('findByUuid')->willReturn(null);
        $lookup = new SongLookupService($songs, $albums, $this->createStub(Connection::class));

        self::assertEquals(new SongLyricSignature('Bare', null, null, null), $lookup->findLyricSignature($song->getId()));
    }

    public function testASongWithTextHasLyricsAndABlankOneHasNone(): void
    {
        $lyrical = Song::create(Uuid::v7(), 'Lyrical', '/lyrical.flac', 1, 'audio/flac', lyrics: '[00:01.00]A line');
        $emptied = Song::create(Uuid::v7(), 'Emptied', '/emptied.flac', 1, 'audio/flac', lyrics: '');
        $songs = $this->createStub(SongRepositoryInterface::class);
        $songs->method('findByUuid')->willReturnCallback(static fn (Uuid $id): ?Song => array_find(
            [$lyrical, $emptied],
            static fn (Song $song): bool => $song->getId()->equals($id),
        ));
        $lookup = new SongLookupService($songs, $this->createStub(AlbumRepositoryInterface::class), $this->createStub(Connection::class));

        self::assertSame('[00:01.00]A line', $lookup->findLyrics($lyrical->getId()));
        self::assertTrue($lookup->findLyricSignature($lyrical->getId())?->hasLyrics);
        self::assertNull($lookup->findLyrics($emptied->getId()));
        self::assertFalse($lookup->findLyricSignature($emptied->getId())?->hasLyrics);
        self::assertNull($lookup->findLyrics(Uuid::v7()));
    }

    public function testBatchedLyricSignaturesAreKeyedBySongIdAndKeepAMissingArtistAndLengthAsNull(): void
    {
        $credited = Uuid::v7();
        $bare = Uuid::v7();
        $connection = $this->createStub(Connection::class);
        // PostgreSQL drivers may return double precision as a string.
        $connection->method('fetchAllAssociative')->willReturn([
            ['id' => $credited->toString(), 'title' => 'The Song', 'artist_name' => 'The Artist', 'album_title' => 'The Album', 'length' => '233.5', 'has_lyrics' => true],
            ['id' => $bare->toString(), 'title' => 'Bare', 'artist_name' => null, 'album_title' => 'The Album', 'length' => null, 'has_lyrics' => false],
        ]);
        $lookup = new SongLookupService($this->createStub(SongRepositoryInterface::class), $this->createStub(AlbumRepositoryInterface::class), $connection);

        self::assertEquals([
            $credited->toString() => new SongLyricSignature('The Song', 'The Artist', 'The Album', 233.5, hasLyrics: true),
            $bare->toString() => new SongLyricSignature('Bare', null, 'The Album', null),
        ], $lookup->findLyricSignatures([$credited, $bare, Uuid::v7()]));
    }
}
