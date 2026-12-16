<?php

declare(strict_types=1);

namespace App\Tests\Functional\Controller;

use App\Auth\Domain\Model\User;
use App\Catalog\Infrastructure\Doctrine\Entity\AlbumEntity;
use App\Catalog\Infrastructure\Doctrine\Entity\SongEntity;
use App\Library\Application\Port\LibraryAccessPortInterface;
use App\Library\Infrastructure\Doctrine\Entity\LibraryEntity;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Tests\Functional\TestCase;
use Symfony\Component\HttpFoundation\Response;

/**
 * Functional tests for user favorites (Favorites bounded context).
 *
 * Covers FavoritesController:
 *   GET    /api/favorites/              list (with pagination + type filter)
 *   POST   /api/favorites/              add (201)
 *   DELETE /api/favorites/{publicId}    remove
 */
final class FavoritesControllerTest extends TestCase
{
    // ---------------------------------------------------------------
    // GET / (index)
    // ---------------------------------------------------------------

    public function testIndexRequiresAuthentication(): void
    {
        $response = $this->anonymousRequest('GET', '/api/favorites/');

        $this->assertJsonResponse($response, 401);
    }

    public function testIndexReturnsEmptyForNewUser(): void
    {
        $user = $this->createTestUser();

        $data = $this->assertJsonResponse(
            $this->authenticatedRequest('GET', '/api/favorites/', $user),
            200,
        );

        $this->assertSame([], $data['data']);
        $this->assertSame(0, $data['meta']['total']);
    }

    public function testIndexReturnsAddedFavorites(): void
    {
        $user = $this->createTestUser();
        $this->addFavorite($user, 'song', 'song-abc123');

        $data = $this->assertJsonResponse(
            $this->authenticatedRequest('GET', '/api/favorites/', $user),
            200,
        );

        $this->assertCount(1, $data['data']);
        $this->assertSame(1, $data['meta']['total']);
    }

    public function testIndexFiltersByEntityType(): void
    {
        $user = $this->createTestUser();
        $this->addFavorite($user, 'song', 'song-1');
        $this->addFavorite($user, 'album', 'album-1');

        $data = $this->assertJsonResponse(
            $this->authenticatedRequest('GET', '/api/favorites/?entityType=song', $user),
            200,
        );

        $this->assertCount(1, $data['data']);
        $this->assertSame(1, $data['meta']['total']);
    }

    public function testIndexIsolatesByUser(): void
    {
        $user = $this->createTestUser();
        $other = $this->createTestUser();
        $this->addFavorite($user, 'song', 'song-1');
        $this->addFavorite($other, 'song', 'song-2');

        $data = $this->assertJsonResponse(
            $this->authenticatedRequest('GET', '/api/favorites/', $user),
            200,
        );

        $this->assertCount(1, $data['data']);
    }

    // ---------------------------------------------------------------
    // POST / (add)
    // ---------------------------------------------------------------

    public function testAddRequiresAuthentication(): void
    {
        $response = $this->anonymousRequest('POST', '/api/favorites/', [
            'entityType' => 'song',
            'entityPublicId' => 'song-1',
        ]);

        $this->assertJsonResponse($response, 401);
    }

    public function testAddReturns201(): void
    {
        $user = $this->createTestUser();

        $response = $this->addFavorite($user, 'song', 'song-create');
        $this->assertSame(201, $response->getStatusCode());

        // created() returns flat data (no 'data' wrapper)
        $data = json_decode($response->getContent(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('song', $data['entityType']);
    }

    public function testAddingAFavoriteAgainAnswers201WithTheStoredOne(): void
    {
        $user = $this->createTestUser();
        $first = $this->assertJsonResponse($this->addFavorite($user, 'album', 'album-again'), 201);

        $again = $this->authenticatedRequest('POST', '/api/favorites/', $user, [
            'entityType' => 'album',
            'entityPublicId' => $first['entityPublicId'],
        ]);

        self::assertSame($first, $this->assertJsonResponse($again, 201));
        $favorites = $this->assertJsonResponse($this->authenticatedRequest('GET', '/api/favorites/', $user), 200);
        self::assertSame(1, $favorites['meta']['total']);
    }

    public function testAddWithInvalidEntityTypeFailsValidation(): void
    {
        $user = $this->createTestUser('favorite-validation-' . bin2hex(random_bytes(4)) . '@baander.app');

        $response = $this->authenticatedRequest('POST', '/api/favorites/', $user, [
            'entityType' => 'movie',
            'entityPublicId' => 'movie-1',
        ]);

        $data = $this->assertJsonResponse($response, 422);
        $this->assertArrayHasKey('entityType', $data['error']['details']);

        $favorites = $this->assertJsonResponse(
            $this->authenticatedRequest('GET', '/api/favorites/', $user),
            200,
        );
        $this->assertSame([], $favorites['data']);
        $this->assertSame(0, $favorites['meta']['total']);
    }

    public function testAddWithBlankEntityPublicIdFailsValidation(): void
    {
        $user = $this->createTestUser();

        $response = $this->authenticatedRequest('POST', '/api/favorites/', $user, [
            'entityType' => 'song',
            'entityPublicId' => '',
        ]);

        $this->assertJsonResponse($response, 422);
    }

    public function testInternalUuidAndInaccessiblePublicIdAreRejected(): void
    {
        $user = $this->createTestUser();
        $response = $this->authenticatedRequest('POST', '/api/favorites/', $user, [
            'entityType' => 'song', 'entityPublicId' => (new Uuid())->toString(),
        ]);
        self::assertSame(422, $response->getStatusCode());
        $other = $this->createTestUser();
        $created = $this->addFavorite($other, 'song', 'hidden-song');
        $hidden = json_decode($created->getContent(), true, flags: JSON_THROW_ON_ERROR);
        $response = $this->authenticatedRequest('POST', '/api/favorites/', $user, [
            'entityType' => 'song', 'entityPublicId' => $hidden['entityPublicId'],
        ]);
        self::assertSame(404, $response->getStatusCode());
    }

    // ---------------------------------------------------------------
    // DELETE /{publicId} (remove)
    // ---------------------------------------------------------------

    public function testRemoveRequiresAuthentication(): void
    {
        $response = $this->anonymousRequest('DELETE', '/api/favorites/someid');

        $this->assertJsonResponse($response, 401);
    }

    public function testRemoveDeletesFavorite(): void
    {
        $user = $this->createTestUser();
        $response = $this->addFavorite($user, 'song', 'song-del');
        $data = json_decode($response->getContent(), true, 512, JSON_THROW_ON_ERROR);
        $publicId = $data['publicId'];

        $response = $this->authenticatedRequest('DELETE', '/api/favorites/' . $publicId, $user);
        $this->assertSame(200, $response->getStatusCode());

        // Gone from the list.
        $listData = $this->assertJsonResponse(
            $this->authenticatedRequest('GET', '/api/favorites/', $user),
            200,
        );
        $this->assertSame(0, $listData['meta']['total']);
    }

    // ---------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------

    private function addFavorite(User $user, string $entityType, string $entityPublicId): Response
    {
        $library = new LibraryEntity('Favorites', 'favorites-' . bin2hex(random_bytes(4)), '/media/favorites/' . bin2hex(random_bytes(4)), 'music', 'local');
        $album = new AlbumEntity(new PublicId(), $library, 'Favorite album', 'album');
        $song = new SongEntity(new PublicId(), $album, 'Favorite song', '/media/favorites/song.flac', 1, 'audio/flac');
        foreach ([$library, $album, $song] as $entity) {
            $this->entityManager->persist($entity);
        }
        $this->entityManager->flush();
        static::getContainer()->get(LibraryAccessPortInterface::class)->grant($user->getId(), $library->getId());
        $publicId = $entityType === 'song' ? $song->getPublicId() : $album->getPublicId();
        return $this->authenticatedRequest('POST', '/api/favorites/', $user, [
            'entityType' => $entityType,
            'entityPublicId' => $publicId->toString(),
        ]);
    }
}
