<?php

declare(strict_types=1);

namespace App\Tests\Unit\Catalog\Interface\Controller;

use App\Activity\Application\Exception\LoveMemberGoneException;
use App\Activity\Application\Port\LoveKind;
use App\Auth\Application\Port\AuthenticatedUserIdentityInterface;
use App\Catalog\Application\Port\MemberLoveInterface;
use App\Catalog\Interface\Controller\MemberAlbumLoveController;
use App\Catalog\Interface\Controller\MemberArtistLoveController;
use App\Catalog\Interface\Controller\MemberMovieLoveController;
use App\Catalog\Interface\Controller\MemberSongLoveController;
use App\Library\Application\Port\LibraryReadScopeProviderInterface;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\SearchOptions;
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

/**
 * The love endpoints every member love controller serves for its kind of item: each answer names
 * the authenticated member, the kind and the member's library scope to the member love port, and
 * is private and never stored.
 */
abstract class MemberLoveControllerTestCase extends TestCase
{
    abstract protected static function kind(): LoveKind;

    /** The controller under test, with stubs for what it reads to build its resources. */
    abstract protected function controller(MemberLoveInterface $loves, LibraryReadScopeProviderInterface $scopes, Security $security): MemberSongLoveController|MemberAlbumLoveController|MemberArtistLoveController|MemberMovieLoveController;

    public function testStateRequiresAPrincipal(): void
    {
        $loves = $this->createMock(MemberLoveInterface::class);
        $loves->expects(self::never())->method('state');

        $this->expectException(UnauthorizedHttpException::class);
        $this->controller($loves, $this->createStub(LibraryReadScopeProviderInterface::class), $this->anonymous())
            ->state(Request::create('/api/user/loved/state'));
    }

    public function testStateAsksForEachNamedItemOnceAndAnswersPrivately(): void
    {
        $member = Uuid::v7();
        $item = new PublicId();
        $other = new PublicId();
        $scope = LibraryReadScope::none();
        $loves = $this->createMock(MemberLoveInterface::class);
        $loves->expects(self::once())->method('state')
            ->with($member, static::kind(), $scope, [$item, $other])
            ->willReturn([$item->toString() => true]);
        $request = Request::create('/api/user/loved/state', 'GET', [self::stateParameter() => implode(',', [$item->toString(), $item->toString(), $other->toString()])]);

        $response = $this->authenticated($loves, $member, $scope)->state($request);

        self::assertSame(['data' => [$item->toString() => true]], json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR));
        self::assertPrivate($response->headers->get('Cache-Control'));
    }

    public function testAnEmptyStateAnswersAnObject(): void
    {
        $loves = $this->createStub(MemberLoveInterface::class);
        $loves->method('state')->willReturn([]);

        $response = $this->authenticated($loves, Uuid::v7(), LibraryReadScope::none())->state(Request::create('/api/user/loved/state'));

        self::assertSame('{"data":{}}', $response->getContent());
    }

    /** @return iterable<string, array{mixed}> */
    public static function invalidStateIds(): iterable
    {
        yield 'invalid scalar' => ['one item'];
        yield 'invalid public ID' => ['invalid'];
        yield 'nested array' => [[[]]];
        yield 'oversized batch' => [implode(',', array_fill(0, 101, (new PublicId())->toString()))];
    }

    #[DataProvider('invalidStateIds')]
    public function testAnInvalidStateBatchIsRejected(mixed $ids): void
    {
        $loves = $this->createMock(MemberLoveInterface::class);
        $loves->expects(self::never())->method('state');
        $request = Request::create('/api/user/loved/state', 'GET', [self::stateParameter() => $ids]);

        try {
            $this->authenticated($loves, Uuid::v7(), LibraryReadScope::none())->state($request);
            self::fail('The batch must be rejected.');
        } catch (InvalidQueryParameter $rejected) {
            self::assertSame(self::stateParameter(), $rejected->parameter);
        }
    }

    public function testTheListPagesByNumberAndAnswersPrivately(): void
    {
        $member = Uuid::v7();
        $scope = LibraryReadScope::none();
        $loves = $this->createMock(MemberLoveInterface::class);
        $loves->expects(self::once())->method('loved')
            ->with($member, static::kind(), $scope, self::callback(static fn (SearchOptions $options): bool => $options->getOffset() === 5 && $options->getLimit() === 5))
            ->willReturn(SearchResult::empty());

        $response = $this->authenticated($loves, $member, $scope)->index(Request::create('/api/user/loved?page=2&limit=5'));
        $body = json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR);

        self::assertSame([], $body['data']);
        self::assertSame([2, 5, 0], [$body['meta']['current_page'], $body['meta']['per_page'], $body['meta']['total']]);
        self::assertPrivate($response->headers->get('Cache-Control'));
    }

    /** @return iterable<string, array{bool}> */
    public static function loveStates(): iterable
    {
        yield 'set' => [true];
        yield 'remove' => [false];
    }

    #[DataProvider('loveStates')]
    public function testAChangeNamesTheItemAndItsStateAndAnswersPrivately(bool $loved): void
    {
        $member = Uuid::v7();
        $item = new PublicId();
        $scope = LibraryReadScope::none();
        $loves = $this->createMock(MemberLoveInterface::class);
        $loves->expects(self::once())->method('set')->with($member, static::kind(), $scope, $item, $loved);
        $controller = $this->authenticated($loves, $member, $scope);

        $response = $loved ? $controller->set($item->toString()) : $controller->remove($item->toString());

        self::assertSame(
            ['data' => [lcfirst(static::kind()->name) . 'PublicId' => $item->toString(), 'favorited' => $loved]],
            json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR),
        );
        self::assertPrivate($response->headers->get('Cache-Control'));
    }

    #[DataProvider('loveStates')]
    public function testAChangeRequiresAPrincipal(bool $loved): void
    {
        $loves = $this->createMock(MemberLoveInterface::class);
        $loves->expects(self::never())->method('set');
        $controller = $this->controller($loves, $this->createStub(LibraryReadScopeProviderInterface::class), $this->anonymous());

        $this->expectException(UnauthorizedHttpException::class);
        $item = new PublicId()->toString();
        $loved ? $controller->set($item) : $controller->remove($item);
    }

    /** A set that waited for its member's account deletion answers as for a deleted account. */
    public function testASetForAMemberWhoseAccountWasDeletedMeanwhileRequiresAuthentication(): void
    {
        $loves = $this->createStub(MemberLoveInterface::class);
        $loves->method('set')->willThrowException(new LoveMemberGoneException());

        $this->expectException(UnauthorizedHttpException::class);
        $this->authenticated($loves, Uuid::v7(), LibraryReadScope::none())->set(new PublicId()->toString());
    }

    protected function authenticated(MemberLoveInterface $loves, Uuid $member, LibraryReadScope $scope): MemberSongLoveController|MemberAlbumLoveController|MemberArtistLoveController|MemberMovieLoveController
    {
        $principal = $this->createStubForIntersectionOfInterfaces([UserInterface::class, AuthenticatedUserIdentityInterface::class]);
        $principal->method('getId')->willReturn($member->toString());
        $security = $this->createStub(Security::class);
        $security->method('getUser')->willReturn($principal);
        $scopes = $this->createStub(LibraryReadScopeProviderInterface::class);
        $scopes->method('current')->willReturn($scope);

        return $this->controller($loves, $scopes, $security);
    }

    private function anonymous(): Security
    {
        $security = $this->createStub(Security::class);
        $security->method('getUser')->willReturn(null);

        return $security;
    }

    private static function stateParameter(): string
    {
        return lcfirst(static::kind()->name) . 'Ids';
    }

    private static function assertPrivate(?string $cacheControl): void
    {
        self::assertStringContainsString('private', (string) $cacheControl);
        self::assertStringContainsString('no-store', (string) $cacheControl);
    }
}
