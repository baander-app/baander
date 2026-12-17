<?php

declare(strict_types=1);

namespace App\Tests\Unit\Catalog\Interface\Controller;

use App\Activity\Application\Exception\LoveMemberGoneException;
use App\Auth\Application\Port\AuthenticatedUserIdentityInterface;
use App\Catalog\Application\Port\MemberMovieLoveInterface;
use App\Catalog\Interface\Controller\MemberMovieLoveController;
use App\Library\Application\Port\LibraryReadScopeProviderInterface;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\SearchResult;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use App\Shared\Interface\Exception\InvalidQueryParameter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\UnauthorizedHttpException;
use Symfony\Component\Security\Core\User\UserInterface;

final class MemberMovieLoveControllerTest extends TestCase
{
    public function testStateRequiresAPrincipal(): void
    {
        $favorites = $this->createMock(MemberMovieLoveInterface::class);
        $favorites->expects(self::never())->method('state');
        $security = $this->createStub(Security::class);
        $security->method('getUser')->willReturn(null);
        $controller = new MemberMovieLoveController($favorites, $this->createStub(LibraryReadScopeProviderInterface::class), $security);

        $this->expectException(UnauthorizedHttpException::class);
        $controller->state(Request::create('/api/user/movies/loved/state'));
    }

    public function testStateUsesTheAuthenticatedMemberAndHidesEmptyResultsInPrivateResponses(): void
    {
        $member = Uuid::v7();
        $movie = new PublicId();
        $scope = LibraryReadScope::none();
        $favorites = $this->createMock(MemberMovieLoveInterface::class);
        $favorites->expects(self::once())->method('state')->with($member, $scope, [$movie])->willReturn([]);
        $controller = $this->controller($favorites, $member, $scope);
        $response = $controller->state(Request::create('/api/user/movies/loved/state', 'GET', ['movieIds' => $movie->toString() . ',' . $movie->toString()]));

        self::assertSame('{"data":{}}', $response->getContent());
        self::assertStringContainsString('private', (string) $response->headers->get('Cache-Control'));
        self::assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
    }

    /** @return iterable<string,array{mixed}> */
    public static function invalidMovieIds(): iterable
    {
        yield 'invalid scalar' => ['one movie'];
        yield 'invalid public ID' => ['invalid'];
        yield 'nested array' => [[[]]];
        yield 'oversized batch' => [implode(',', array_fill(0, 101, (new PublicId())->toString()))];
    }

    #[DataProvider('invalidMovieIds')]
    public function testInvalidMovieStateBatchIsRejected(mixed $values): void
    {
        $favorites = $this->createMock(MemberMovieLoveInterface::class);
        $favorites->expects(self::never())->method('state');
        $controller = $this->controller($favorites, Uuid::v7(), LibraryReadScope::none());

        $this->expectException(InvalidQueryParameter::class);
        $controller->state(Request::create('/api/user/movies/loved/state', 'GET', ['movieIds' => $values]));
    }

    public function testMovieListUsesNumberedPagingAndPrivateCacheControl(): void
    {
        $member = Uuid::v7();
        $scope = LibraryReadScope::none();
        $favorites = $this->createMock(MemberMovieLoveInterface::class);
        $favorites->expects(self::once())->method('movies')
            ->with($member, $scope, self::callback(static fn ($options): bool => $options->getOffset() === 5 && $options->getLimit() === 5))
            ->willReturn(SearchResult::empty());
        $controller = $this->controller($favorites, $member, $scope);

        $response = $controller->index(Request::create('/api/user/movies/loved?page=2&limit=5'));
        $body = json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR);

        self::assertSame([], $body['data']);
        self::assertSame(2, $body['meta']['current_page']);
        self::assertSame(0, $body['meta']['total']);
        self::assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
    }

    #[DataProvider('loveStates')]
    public function testLoveWritesUseTheAuthenticatedMemberAndExplicitState(bool $loved): void
    {
        $member = Uuid::v7();
        $movie = new PublicId();
        $scope = LibraryReadScope::none();
        $favorites = $this->createMock(MemberMovieLoveInterface::class);
        $favorites->expects(self::once())->method('set')->with($member, $scope, $movie, $loved);
        $controller = $this->controller($favorites, $member, $scope);

        $response = $loved ? $controller->set($movie->toString()) : $controller->remove($movie->toString());
        $body = json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR);

        self::assertSame(['moviePublicId' => $movie->toString(), 'favorited' => $loved], $body['data']);
        self::assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
    }

    #[DataProvider('loveStates')]
    public function testLoveWritesRequireAuthentication(bool $loved): void
    {
        $favorites = $this->createMock(MemberMovieLoveInterface::class);
        $favorites->expects(self::never())->method('set');
        $security = $this->createStub(Security::class);
        $security->method('getUser')->willReturn(null);
        $controller = new MemberMovieLoveController($favorites, $this->createStub(LibraryReadScopeProviderInterface::class), $security);

        $this->expectException(UnauthorizedHttpException::class);
        $movie = new PublicId()->toString();
        $loved ? $controller->set($movie) : $controller->remove($movie);
    }

    /** A set that waited for its member's account deletion answers as for a deleted account. */
    public function testALoveOfAMemberWhoseAccountWasDeletedMeanwhileRequiresAuthentication(): void
    {
        $member = Uuid::v7();
        $favorites = $this->createStub(MemberMovieLoveInterface::class);
        $favorites->method('set')->willThrowException(new LoveMemberGoneException());
        $controller = $this->controller($favorites, $member, LibraryReadScope::none());

        $this->expectException(UnauthorizedHttpException::class);
        $controller->set(new PublicId()->toString());
    }

    /** @return iterable<string,array{bool}> */
    public static function loveStates(): iterable
    {
        yield 'set' => [true];
        yield 'remove' => [false];
    }

    private function controller(MemberMovieLoveInterface $favorites, Uuid $member, LibraryReadScope $scope): MemberMovieLoveController
    {
        $principal = $this->createStubForIntersectionOfInterfaces([UserInterface::class, AuthenticatedUserIdentityInterface::class]);
        $principal->method('getId')->willReturn($member->toString());
        $security = $this->createStub(Security::class);
        $security->method('getUser')->willReturn($principal);
        $scopes = $this->createStub(LibraryReadScopeProviderInterface::class);
        $scopes->method('current')->willReturn($scope);

        return new MemberMovieLoveController($favorites, $scopes, $security);
    }
}
