<?php

declare(strict_types=1);

namespace App\Tests\Functional\Catalog\Interface\Controller;

use App\Catalog\Application\Port\PersonalMovieCollectionPortInterface;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\SearchOptions;
use App\Shared\Domain\Model\SearchResult;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use App\Tests\Functional\TestCase;
use PHPUnit\Framework\MockObject\MockObject;

final class PersonalMovieCollectionControllerTest extends TestCase
{
    private PersonalMovieCollectionPortInterface&MockObject $collections;

    protected function setUp(): void
    {
        parent::setUp();
        $this->collections = $this->createMock(PersonalMovieCollectionPortInterface::class);
        static::getContainer()->set(PersonalMovieCollectionPortInterface::class, $this->collections);
    }

    public function testListUsesTheAuthenticatedOwnerAndValidatesPaging(): void
    {
        $user = $this->createTestUser();
        $this->collections->expects(self::once())->method('search')->willReturnCallback(function (Uuid $owner, LibraryReadScope $scope, SearchOptions $options) use ($user): SearchResult {
            self::assertEquals($user->getId(), $owner);
            self::assertSame('Friday', $options->getQuery());
            self::assertSame(2, $options->getLimit());
            self::assertSame(2, $options->getOffset());
            return SearchResult::create([$this->view()], 3);
        });
        $response = $this->authenticatedRequest('GET', '/api/movies/collections?q=Friday&page=2&limit=2', $user);
        $body = $this->assertJsonResponse($response, 200);
        self::assertSame('Friday Picks', $body['data'][0]['name']);
        self::assertArrayNotHasKey('movies', $body['data'][0]);
        self::assertSame(3, $body['meta']['total']);
        $this->assertJsonResponse($this->authenticatedRequest('GET', '/api/movies/collections?page=0', $user), 400);
    }

    public function testCreateReturnsTheCollectionEnvelopeAndRejectsBlankNames(): void
    {
        $user = $this->createTestUser();
        $view = $this->view();
        $this->collections->expects(self::once())->method('create')->with($user->getId(), self::anything(), 'Friday Picks')->willReturn($view);
        $body = $this->assertJsonResponse($this->authenticatedRequest('POST', '/api/movies/collections', $user, ['name' => 'Friday Picks']), 201);
        self::assertSame($view['publicId'], $body['data']['publicId']);
        $this->assertJsonResponse($this->authenticatedRequest('POST', '/api/movies/collections', $user, ['name' => '   ']), 422);
    }

    public function testReorderPassesTheDisplayedRevisionAndMoviePublicIds(): void
    {
        $user = $this->createTestUser();
        $id = new PublicId();
        $movie = new PublicId();
        $this->collections->expects(self::once())->method('reorder')->with($user->getId(), self::anything(), $id, 4, [$movie])->willReturn($this->view());
        $this->assertJsonResponse($this->authenticatedRequest('PUT', '/api/movies/collections/' . $id . '/order', $user, ['revision' => 4, 'movieIds' => [$movie->toString()]]), 200);
    }

    public function testMutationsUseTheAuthenticatedOwnerAndRouteIdentifiers(): void
    {
        $user = $this->createTestUser();
        $owner = $user->getId();
        $collection = new PublicId();
        $movie = new PublicId();
        $path = '/api/movies/collections/' . $collection;
        $collectionMovie = $path . '/movies/' . $movie;
        $view = $this->view();

        $this->collections->expects(self::once())->method('rename')->with($owner, self::anything(), $collection, 'Saturday Picks')->willReturn($view);
        $this->collections->expects(self::once())->method('addMovie')->with($owner, self::anything(), $collection, $movie)->willReturn($view);
        $this->collections->expects(self::once())->method('removeMovie')->with($owner, self::anything(), $collection, $movie)->willReturn($view);
        $this->collections->expects(self::once())->method('delete')->with($owner, $collection);

        $this->assertJsonResponse($this->authenticatedRequest('PATCH', $path, $user, ['name' => 'Saturday Picks']), 200);
        $this->assertJsonResponse($this->authenticatedRequest('PUT', $collectionMovie, $user), 200);
        $this->assertJsonResponse($this->authenticatedRequest('DELETE', $collectionMovie, $user), 200);
        self::assertSame(204, $this->authenticatedRequest('DELETE', $path, $user)->getStatusCode());
    }

    /** @return array{publicId:string,name:string,revision:int,count:int,posterUrl:null,movies:array{}} */
    private function view(): array
    {
        return ['publicId' => new PublicId()->toString(), 'name' => 'Friday Picks', 'revision' => 1, 'count' => 0, 'posterUrl' => null, 'movies' => []];
    }
}
