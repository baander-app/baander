<?php

declare(strict_types=1);

namespace App\Tests\Unit\Catalog\Interface\Controller;

use App\Auth\Application\Port\AuthenticatedUserIdentityInterface;
use App\Catalog\Application\Port\MovieSearchReadInterface;
use App\Catalog\Application\Port\MoviePeopleReadInterface;
use App\Catalog\Interface\Controller\MovieSearchController;
use App\Library\Application\Port\LibraryReadScopeProviderInterface;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\Model\SearchOptions;
use App\Shared\Domain\Model\SearchResult;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\UnauthorizedHttpException;
use Symfony\Component\Security\Core\User\UserInterface;

final class MovieSearchControllerTest extends TestCase
{
    public function testMovieSearchRequiresMemberIdentity(): void
    {
        $search = $this->createMock(MovieSearchReadInterface::class);
        $search->expects(self::never())->method('search');
        $security = $this->createStub(Security::class);
        $security->method('getUser')->willReturn(null);
        $controller = new MovieSearchController($search, $this->createStub(LibraryReadScopeProviderInterface::class), $security, $this->createStub(MoviePeopleReadInterface::class));

        $this->expectException(UnauthorizedHttpException::class);
        $controller->search(Request::create('/api/movies/search?q=Friday'));
    }

    public function testMovieSearchUsesMemberScopeAndNeverSharedCachesCollections(): void
    {
        $member = Uuid::v7();
        $scope = LibraryReadScope::none();
        $search = $this->createMock(MovieSearchReadInterface::class);
        $search->expects(self::once())->method('search')->with($member, $scope, 'Friday')->willReturn([
            'movies' => [],
            'people' => [],
            'franchises' => [],
            'collections' => [],
        ]);
        $principal = $this->createStubForIntersectionOfInterfaces([UserInterface::class, AuthenticatedUserIdentityInterface::class]);
        $principal->method('getId')->willReturn($member->toString());
        $security = $this->createStub(Security::class);
        $security->method('getUser')->willReturn($principal);
        $scopes = $this->createStub(LibraryReadScopeProviderInterface::class);
        $scopes->method('current')->willReturn($scope);
        $controller = new MovieSearchController($search, $scopes, $security, $this->createStub(MoviePeopleReadInterface::class));

        $response = $controller->search(Request::create('/api/movies/search?q=Friday'));

        self::assertSame(['data' => ['movies' => [], 'people' => [], 'franchises' => [], 'collections' => []]], json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR));
        self::assertStringContainsString('private', (string) $response->headers->get('Cache-Control'));
        self::assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
    }

    public function testPeopleContinuationRequiresMemberIdentity(): void
    {
        $people = $this->createMock(MoviePeopleReadInterface::class);
        $people->expects(self::never())->method('searchMovies');
        $security = $this->createStub(Security::class);
        $security->method('getUser')->willReturn(null);
        $controller = new MovieSearchController(
            $this->createStub(MovieSearchReadInterface::class),
            $this->createStub(LibraryReadScopeProviderInterface::class),
            $security,
            $people,
        );

        $this->expectException(UnauthorizedHttpException::class);
        $controller->people(Request::create('/api/movies/search/people?q=Stage'));
    }

    public function testPeopleContinuationPagesOnlyScopedMovieCredits(): void
    {
        $member = Uuid::v7();
        $scope = LibraryReadScope::none();
        $person = ['publicId' => '1uFgCp49-Wryb0rhSv9Fr', 'name' => 'Stage Performer', 'movieCount' => 2];
        $people = $this->createMock(MoviePeopleReadInterface::class);
        $people->expects(self::once())->method('searchMovies')
            ->with(self::equalTo(SearchOptions::create('Stage', 7, 7)), $scope)
            ->willReturn(SearchResult::create([$person], 8));
        $principal = $this->createStubForIntersectionOfInterfaces([UserInterface::class, AuthenticatedUserIdentityInterface::class]);
        $principal->method('getId')->willReturn($member->toString());
        $security = $this->createStub(Security::class);
        $security->method('getUser')->willReturn($principal);
        $scopes = $this->createStub(LibraryReadScopeProviderInterface::class);
        $scopes->method('current')->willReturn($scope);
        $controller = new MovieSearchController($this->createStub(MovieSearchReadInterface::class), $scopes, $security, $people);

        $response = $controller->people(Request::create('/api/movies/search/people?q=Stage&page=2&limit=7'));

        self::assertSame([
            'data' => [$person],
            'meta' => ['current_page' => 2, 'last_page' => 2, 'per_page' => 7, 'total' => 8],
        ], json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR));
        self::assertStringContainsString('private', (string) $response->headers->get('Cache-Control'));
        self::assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
    }
}
