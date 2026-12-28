<?php

declare(strict_types=1);

namespace App\Tests\Unit\Catalog\Interface\Controller;

use App\Activity\Application\Port\LoveKind;
use App\Auth\Application\Port\AuthenticatedUserIdentityInterface;
use App\Catalog\Application\Port\AlbumPortInterface;
use App\Catalog\Application\Port\MemberLoveInterface;
use App\Catalog\Application\Service\AlbumListEntries;
use App\Catalog\Domain\Model\Album;
use App\Catalog\Interface\Controller\MemberAlbumLoveController;
use App\Library\Application\Port\LibraryReadScopeProviderInterface;
use App\Media\Application\Port\ImagePortInterface;
use App\Media\Domain\Model\Image;
use App\Shared\Application\Http\PublicOrigins;
use App\Shared\Domain\Model\SearchResult;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\User\UserInterface;

final class MemberAlbumLoveControllerTest extends MemberLoveControllerTestCase
{
    protected static function kind(): LoveKind
    {
        return LoveKind::Album;
    }

    protected function controller(MemberLoveInterface $loves, LibraryReadScopeProviderInterface $scopes, Security $security): MemberAlbumLoveController
    {
        return new MemberAlbumLoveController(
            $loves,
            $scopes,
            $security,
            new AlbumListEntries($this->createStub(AlbumPortInterface::class), $this->createStub(ImagePortInterface::class)),
            new PublicOrigins('https://baander.app'),
        );
    }

    public function testTheListShowsEachAlbumWithItsCoverUnderThePublicOriginAndItsCreditedArtists(): void
    {
        $cover = Image::create('/covers/cover.jpg', 'jpg', 'image/jpeg', 1, 1, 1, 'album');
        $album = Album::create(new Uuid(), 'Abbey Road', 'studio');
        $album->setCoverImage($cover->getId());
        $bare = Album::create(new Uuid(), 'Let It Be', 'studio');
        $loves = $this->createStub(MemberLoveInterface::class);
        $loves->method('loved')->willReturn(SearchResult::create([$album, $bare], 2));
        $albums = $this->createStub(AlbumPortInterface::class);
        $albums->method('getArtistNamesForAlbums')
            ->willReturn([$album->getId()->toString() => [['publicId' => 'artist-of-the-album-01', 'name' => 'The Beatles', 'role' => 'primary']]]);
        $images = $this->createMock(ImagePortInterface::class);
        $images->expects(self::once())->method('findByUuids')->with([$cover->getId()])
            ->willReturn([$cover->getId()->toString() => $cover]);
        $principal = $this->createStubForIntersectionOfInterfaces([UserInterface::class, AuthenticatedUserIdentityInterface::class]);
        $principal->method('getId')->willReturn(Uuid::v7()->toString());
        $security = $this->createStub(Security::class);
        $security->method('getUser')->willReturn($principal);
        $scopes = $this->createStub(LibraryReadScopeProviderInterface::class);
        $scopes->method('current')->willReturn(LibraryReadScope::unrestricted());
        $controller = new MemberAlbumLoveController($loves, $scopes, $security, new AlbumListEntries($albums, $images), new PublicOrigins('https://baander.app'));

        $response = $controller->index(Request::create('https://other.baander.app/api/user/albums/loved'));

        $data = json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR)['data'];
        self::assertSame(['Abbey Road', 'Let It Be'], array_column($data, 'title'));
        self::assertSame(['url' => 'https://baander.app/api/images/' . $cover->getPublicId()->toString() . '/file', 'blurhash' => null], $data[0]['coverImage']);
        self::assertSame([['publicId' => 'artist-of-the-album-01', 'name' => 'The Beatles', 'role' => 'primary']], $data[0]['artists']);
        self::assertNull($data[1]['coverImage']);
        self::assertSame([], $data[1]['artists']);
    }
}
