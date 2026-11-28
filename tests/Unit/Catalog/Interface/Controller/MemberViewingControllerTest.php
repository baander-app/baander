<?php

declare(strict_types=1);

namespace App\Tests\Unit\Catalog\Interface\Controller;

use App\Auth\Application\Port\AuthenticatedUserIdentityInterface;
use App\Catalog\Application\Port\MemberViewingReadInterface;
use App\Catalog\Interface\Controller\MemberViewingController;
use App\Library\Application\Port\LibraryReadScopeProviderInterface;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use App\Shared\Interface\Exception\InvalidQueryParameter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\UnauthorizedHttpException;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final class MemberViewingControllerTest extends TestCase
{
    public function testNoPrincipalCannotReadPersonalRows(): void
    {
        $read = $this->createMock(MemberViewingReadInterface::class);
        $read->expects(self::never())->method('continueWatching');
        $security = $this->createStub(Security::class);
        $security->method('getUser')->willReturn(null);
        $controller = new MemberViewingController($read, $this->createStub(LibraryReadScopeProviderInterface::class), $security);
        $this->expectException(UnauthorizedHttpException::class);
        $controller->continueWatching(Request::create('/api/user/continue-watching'));
    }

    public function testPersonalRowsAreScopedAndNeverSharedCached(): void
    {
        $member = Uuid::v7();
        $scope = LibraryReadScope::none();
        $read = $this->createMock(MemberViewingReadInterface::class);
        $read->expects(self::once())->method('continueWatching')->with(self::equalTo($member), $scope, 'movie', 2, 7)
            ->willReturn(['items' => [], 'nextOffset' => null, 'expiresAt' => null]);
        $controller = $this->controller($read, $member, $scope);
        $response = $controller->continueWatching(Request::create('/api/user/continue-watching?kind=movie&offset=2&limit=7'));
        self::assertSame(['data' => ['items' => [], 'nextOffset' => null, 'expiresAt' => null]], json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR));
        self::assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        self::assertStringContainsString('private', (string) $response->headers->get('Cache-Control'));
    }

    /** @return iterable<string,array{string}> */
    public static function invalidQueries(): iterable
    {
        yield 'unknown kind' => ['kind=music'];
        yield 'negative offset' => ['offset=-1'];
        yield 'zero page' => ['limit=0'];
        yield 'oversized page' => ['limit=101'];
        yield 'array input' => ['kind[]=movie'];
    }

    #[DataProvider('invalidQueries')]
    public function testInvalidQueriesNeverReachReadPort(string $query): void
    {
        $read = $this->createMock(MemberViewingReadInterface::class);
        $read->expects(self::never())->method('continueWatching');
        $controller = $this->controller($read, Uuid::v7(), LibraryReadScope::none());
        $this->expectException(InvalidQueryParameter::class);
        $controller->continueWatching(Request::create('/api/user/continue-watching?' . $query));
    }

    public function testUnavailableEpisodeFileRemainsNotFound(): void
    {
        $read = $this->createStub(MemberViewingReadInterface::class);
        $read->method('successor')->willReturn(null);
        $controller = $this->controller($read, Uuid::v7(), LibraryReadScope::none());
        $this->expectException(NotFoundHttpException::class);
        $controller->successor((new PublicId())->toString(), (new PublicId())->toString());
    }

    private function controller(MemberViewingReadInterface $read, Uuid $member, LibraryReadScope $scope): MemberViewingController
    {
        $principal = $this->createStubForIntersectionOfInterfaces([UserInterface::class, AuthenticatedUserIdentityInterface::class]);
        $principal->method('getId')->willReturn($member->toString());
        $security = $this->createStub(Security::class);
        $security->method('getUser')->willReturn($principal);
        $scopes = $this->createStub(LibraryReadScopeProviderInterface::class);
        $scopes->method('current')->willReturn($scope);
        return new MemberViewingController($read, $scopes, $security);
    }
}
