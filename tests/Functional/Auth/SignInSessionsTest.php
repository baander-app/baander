<?php

declare(strict_types=1);

namespace App\Tests\Functional\Auth;

use App\Auth\Application\Command\OAuth\ExchangeRefreshTokenCommand;
use App\Auth\Application\Command\OAuth\IssueTokenCommand;
use App\Auth\Application\Command\OAuth\RevokeRegisteredClientCommand;
use App\Auth\Application\Command\User\ChangePasswordCommand;
use App\Auth\Application\Command\User\DisableUserCommand;
use App\Auth\Application\DTO\ClientCredentials;
use App\Auth\Application\DTO\PasswordStepUp;
use App\Auth\Application\DTO\TokenResponseDTO;
use App\Auth\Application\Exception\OAuthProtocolException;
use App\Auth\Application\Http\AccessTokenAttributes;
use App\Auth\Domain\Model\OAuth\Client;
use App\Auth\Domain\Model\OAuth\SignInGrant;
use App\Auth\Domain\Model\OAuth\TokenId;
use App\Auth\Domain\Model\User;
use App\Auth\Domain\Repository\OAuth\ClientRepositoryInterface;
use App\Auth\Domain\Repository\OAuth\RefreshTokenRepositoryInterface;
use App\Auth\Infrastructure\Security\DoctrineSignInSessions;
use App\Tests\Functional\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

/**
 * A sign-in session, named by its refresh-token chain, stays live across refresh rotations
 * and ends with whatever ends the chain: a logout, a password change from another session,
 * the issuing client's revocation, a detected refresh token reuse, a disable, or stored state
 * a refresh would refuse.
 *
 * The adapter is built here from the test's connection and a request stack the test owns, so
 * currentChain() reads exactly the requests a test pushes. The test firewall's
 * TestAuthenticator sets no access token id, so requests that need it get it from a request
 * listener, as the production authenticator would set it.
 */
final class SignInSessionsTest extends TestCase
{
    private const string DPOP_JKT = 'sign-in-sessions-test-jkt';
    private const string PASSWORD = 'password123';

    private RequestStack $requestStack;
    private DoctrineSignInSessions $sessions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->requestStack = new RequestStack();
        $this->sessions = new DoctrineSignInSessions($this->entityManager->getConnection(), $this->requestStack);
    }

    public function testCurrentChainIsTheChainOfTheAccessTokenThatAuthenticatedTheMainRequest(): void
    {
        $user = $this->createTestUser();
        $tokens = $this->issueTokens($user, $this->createPlayerClient());
        $main = Request::create('https://baander.app/api/downloads');
        $main->attributes->set(AccessTokenAttributes::TOKEN_ID, self::accessTokenId($tokens));

        $this->requestStack->push($main);
        $this->requestStack->push(Request::create('https://baander.app/api/downloads/sub'));
        try {
            self::assertSame($this->chainIdOf($tokens), $this->sessions->currentChain(), 'A sub-request answers with the main request\'s token.');
        } finally {
            $this->requestStack->pop();
            $this->requestStack->pop();
        }
    }

    public function testCurrentChainIsNullWithoutAnAccessToken(): void
    {
        self::assertNull($this->sessions->currentChain(), 'No request at all.');

        $this->requestStack->push(Request::create('https://baander.app/api/downloads'));
        try {
            self::assertNull($this->sessions->currentChain());
        } finally {
            $this->requestStack->pop();
        }
    }

    public function testCurrentChainIsNullForAnUnknownAccessToken(): void
    {
        $request = Request::create('https://baander.app/api/downloads');
        $request->attributes->set(AccessTokenAttributes::TOKEN_ID, random_bytes(40) |> bin2hex(...));

        $this->requestStack->push($request);
        try {
            self::assertNull($this->sessions->currentChain());
        } finally {
            $this->requestStack->pop();
        }
    }

    public function testCurrentChainIsNullForAnAccessTokenInNoChain(): void
    {
        $tokens = $this->issueTokens($this->createTestUser(), $this->createPlayerClient());
        $accessTokenId = self::accessTokenId($tokens);
        $this->entityManager->getConnection()->executeStatement(
            'UPDATE oauth_access_tokens SET chain_id = NULL WHERE token_id = :tokenId',
            ['tokenId' => $accessTokenId],
        );
        $request = Request::create('https://baander.app/api/downloads');
        $request->attributes->set(AccessTokenAttributes::TOKEN_ID, $accessTokenId);

        $this->requestStack->push($request);
        try {
            self::assertNull($this->sessions->currentChain());
        } finally {
            $this->requestStack->pop();
        }
    }

    public function testASessionStaysLiveAcrossARefreshRotation(): void
    {
        $user = $this->createTestUser();
        $client = $this->createPlayerClient();
        $issued = $this->issueTokens($user, $client);
        $chainId = $this->chainIdOf($issued);

        self::assertTrue($this->sessions->isLive($chainId, $user->getId()));

        $rotated = $this->refresh($client, $issued->getRefreshToken());

        self::assertSame($chainId, $this->chainIdOf($rotated));
        self::assertSame(1, $this->consumedRefreshTokens($chainId), 'The rotation consumed the issued refresh token.');
        self::assertTrue($this->sessions->isLive($chainId, $user->getId()));
    }

    public function testLogoutEndsTheSession(): void
    {
        $user = $this->createTestUser();
        $tokens = $this->issueTokens($user, $this->createPlayerClient());
        $chainId = $this->chainIdOf($tokens);
        self::assertTrue($this->sessions->isLive($chainId, $user->getId()));

        $response = $this->withAccessToken(
            self::accessTokenId($tokens),
            fn (): Response => $this->authenticatedRequest('POST', '/api/auth/logout', $user),
        );

        self::assertSame(Response::HTTP_OK, $response->getStatusCode(), (string) $response->getContent());
        self::assertFalse($this->sessions->isLive($chainId, $user->getId()));
    }

    /** The session that changed the password stays signed in; every other one ends. */
    public function testAPasswordChangeFromAnotherSessionEndsTheSession(): void
    {
        $user = $this->createTestUser(password: self::PASSWORD);
        $client = $this->createPlayerClient();
        $downloading = $this->chainIdOf($this->issueTokens($user, $client));
        $changing = $this->issueTokens($user, $client);
        self::assertTrue($this->sessions->isLive($downloading, $user->getId()));

        $this->bus()->dispatch(new ChangePasswordCommand(
            $user->getId()->toString(),
            new PasswordStepUp(self::PASSWORD),
            'another-baander-password',
            self::accessTokenId($changing),
        ));

        self::assertFalse($this->sessions->isLive($downloading, $user->getId()));
        self::assertTrue($this->sessions->isLive($this->chainIdOf($changing), $user->getId()), 'The changing session moved to the new credential epoch.');
    }

    public function testRevokingTheIssuingClientEndsTheSession(): void
    {
        $user = $this->createTestUser();
        $client = $this->createPlayerClient();
        $chainId = $this->chainIdOf($this->issueTokens($user, $client));
        self::assertTrue($this->sessions->isLive($chainId, $user->getId()));

        $this->bus()->dispatch(new RevokeRegisteredClientCommand($client->getPublicId()));

        self::assertFalse($this->sessions->isLive($chainId, $user->getId()));
    }

    /** Presenting a refresh token whose replacement was already used is reuse, which revokes the chain. */
    public function testRefreshTokenReuseEndsTheSession(): void
    {
        $user = $this->createTestUser();
        $client = $this->createPlayerClient();
        $issued = $this->issueTokens($user, $client);
        $chainId = $this->chainIdOf($issued);
        $this->refresh($client, $this->refresh($client, $issued->getRefreshToken())->getRefreshToken());
        self::assertTrue($this->sessions->isLive($chainId, $user->getId()));

        self::assertSame('invalid_grant', $this->refreshError($client, $issued->getRefreshToken()));

        self::assertFalse($this->sessions->isLive($chainId, $user->getId()));
    }

    public function testDisablingTheAccountEndsTheSession(): void
    {
        $user = $this->createTestUser();
        $chainId = $this->chainIdOf($this->issueTokens($user, $this->createPlayerClient()));
        self::assertTrue($this->sessions->isLive($chainId, $user->getId()));

        $this->bus()->dispatch(new DisableUserCommand($user->getPublicId()->toString()));

        self::assertFalse($this->sessions->isLive($chainId, $user->getId()));
    }

    public function testAnotherMembersChainIsNotLive(): void
    {
        $owner = $this->createTestUser();
        $other = $this->createTestUser();
        $chainId = $this->chainIdOf($this->issueTokens($owner, $this->createPlayerClient()));

        self::assertTrue($this->sessions->isLive($chainId, $owner->getId()));
        self::assertFalse($this->sessions->isLive($chainId, $other->getId()));
    }

    #[DataProvider('malformedChainIds')]
    public function testAMalformedChainIdIsNotLive(string $chainId): void
    {
        $user = $this->createTestUser();
        $this->issueTokens($user, $this->createPlayerClient());

        self::assertFalse($this->sessions->isLive($chainId, $user->getId()));
        self::assertSame(1, (int) $this->entityManager->getConnection()->fetchOne('SELECT 1'), 'The connection stays usable.');
    }

    /** @return iterable<string, array{string}> */
    public static function malformedChainIds(): iterable
    {
        yield 'empty' => [''];
        yield 'not a UUID' => ['chain'];
        yield 'one character short' => ['0193e3c4-5f3a-7b2c-9d1e-2f4a6b8c0d1'];
        yield 'not hexadecimal' => ['0193e3c4-5f3a-7b2c-9d1e-2f4a6b8c0d1g'];
        yield 'SQL' => ["' OR TRUE --"];
    }

    public function testAnUnknownChainIsNotLive(): void
    {
        $user = $this->createTestUser();
        $this->issueTokens($user, $this->createPlayerClient());

        self::assertFalse($this->sessions->isLive('0193e3c4-5f3a-7b2c-9d1e-2f4a6b8c0d1e', $user->getId()));
    }

    /**
     * Each state alone, written without revoking a token, is one a refresh of the chain would
     * refuse, so the session counts as ended.
     */
    /** @param 'chain'|'member'|'client' $subject the row the statement changes */
    #[DataProvider('endedStates')]
    public function testASessionEndsWithStoredStateARefreshWouldRefuse(string $subject, string $sql): void
    {
        $user = $this->createTestUser();
        $client = $this->createPlayerClient();
        $chainId = $this->chainIdOf($this->issueTokens($user, $client));
        self::assertTrue($this->sessions->isLive($chainId, $user->getId()));

        $this->entityManager->getConnection()->executeStatement($sql, ['id' => match ($subject) {
            'chain' => $chainId,
            'member' => $user->getId()->toString(),
            'client' => $client->getId()->toString(),
        }]);

        self::assertSame(0, $this->revokedRefreshTokens($chainId), 'Nothing was revoked.');
        self::assertFalse($this->sessions->isLive($chainId, $user->getId()));
    }

    /** @return iterable<string, array{'chain'|'member'|'client', string}> */
    public static function endedStates(): iterable
    {
        yield 'refresh token expired' => ['chain', "UPDATE oauth_refresh_tokens SET expires_at = clock_timestamp() - interval '1 minute' WHERE chain_id = :id"];
        yield 'chain past its absolute expiry' => ['chain', "UPDATE oauth_refresh_tokens SET chain_expires_at = clock_timestamp() - interval '1 minute' WHERE chain_id = :id"];
        yield 'refresh token consumed without a successor' => ['chain', 'UPDATE oauth_refresh_tokens SET used_at = clock_timestamp() WHERE chain_id = :id'];
        yield 'credential epoch moved past the chain' => ['member', 'UPDATE users SET credential_epoch = credential_epoch + 1 WHERE id = :id'];
        yield 'account disabled' => ['member', 'UPDATE users SET disabled = TRUE WHERE id = :id'];
        yield 'guest expired' => ['member', "UPDATE users SET guest = TRUE, guest_expires_at = clock_timestamp() - interval '1 minute' WHERE id = :id"];
        yield 'client revoked' => ['client', 'UPDATE oauth_clients SET revoked = TRUE WHERE id = :id'];
    }

    #[DataProvider('guestsWithTimeLeft')]
    public function testAGuestWithTimeLeftStaysSignedIn(string $sql): void
    {
        $user = $this->createTestUser();
        $chainId = $this->chainIdOf($this->issueTokens($user, $this->createPlayerClient()));

        $this->entityManager->getConnection()->executeStatement($sql, ['id' => $user->getId()->toString()]);

        self::assertTrue($this->sessions->isLive($chainId, $user->getId()));
    }

    /** @return iterable<string, array{string}> */
    public static function guestsWithTimeLeft(): iterable
    {
        yield 'expiry ahead' => ["UPDATE users SET guest = TRUE, guest_expires_at = clock_timestamp() + interval '1 day' WHERE id = :id"];
        yield 'no expiry' => ['UPDATE users SET guest = TRUE, guest_expires_at = NULL WHERE id = :id'];
    }

    /**
     * Runs the request with the attribute the production authenticator sets for the presenting
     * token. The listener is removed again, so no later request carries it.
     *
     * @param \Closure(): Response $request
     */
    private function withAccessToken(string $accessTokenId, \Closure $request): Response
    {
        $dispatcher = $this->service(EventDispatcherInterface::class);
        $listener = static function (RequestEvent $event) use ($accessTokenId): void {
            $event->getRequest()->attributes->set(AccessTokenAttributes::TOKEN_ID, $accessTokenId);
        };
        $dispatcher->addListener(KernelEvents::REQUEST, $listener, 1024);

        try {
            return $request();
        } finally {
            $dispatcher->removeListener(KernelEvents::REQUEST, $listener);
        }
    }

    /** A public client, which an administrator may revoke. */
    private function createPlayerClient(): Client
    {
        $client = Client::create('Sign-in sessions test player', ['https://player.baander.app/callback']);
        $this->service(ClientRepositoryInterface::class)->saveClient($client);

        return $client;
    }

    private function issueTokens(User $user, Client $client): TokenResponseDTO
    {
        $result = $this->bus()
            ->dispatch(new IssueTokenCommand($client->getId(), $user->getId(), self::DPOP_JKT, 0, SignInGrant::AuthorizationCode))
            ->last(HandledStamp::class)?->getResult();
        self::assertInstanceOf(TokenResponseDTO::class, $result);

        return $result;
    }

    private function refresh(Client $client, ?string $refreshToken): TokenResponseDTO
    {
        $result = $this->bus()
            ->dispatch(new ExchangeRefreshTokenCommand(new ClientCredentials($client->getPublicId()->toString()), $refreshToken, self::DPOP_JKT))
            ->last(HandledStamp::class)?->getResult();
        self::assertInstanceOf(TokenResponseDTO::class, $result);

        return $result;
    }

    /** The OAuth error the token endpoint answers a refresh with. */
    private function refreshError(Client $client, ?string $refreshToken): string
    {
        try {
            $this->refresh($client, $refreshToken);
        } catch (HandlerFailedException $exception) {
            $cause = $exception->getPrevious();
            self::assertInstanceOf(OAuthProtocolException::class, $cause);

            return $cause->error;
        }

        self::fail('The refresh token must not be redeemable.');
    }

    /** The `jti` claim of the access token JWT, which the authenticator stores as the token id. */
    private static function accessTokenId(TokenResponseDTO $tokens): string
    {
        $segments = explode('.', $tokens->getAccessToken());
        self::assertCount(3, $segments, 'The access token is a JWT.');
        $claims = json_decode(base64_decode(strtr($segments[1], '-_', '+/'), true) ?: '', true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($claims);
        self::assertIsString($claims['jti'] ?? null);

        return $claims['jti'];
    }

    private function chainIdOf(TokenResponseDTO $tokens): string
    {
        $refreshToken = $this->service(RefreshTokenRepositoryInterface::class)
            ->findByTokenId(TokenId::fromString((string) $tokens->getRefreshToken()));
        self::assertNotNull($refreshToken);
        $chainId = $refreshToken->getChainId();
        self::assertNotNull($chainId, 'A pair issued with a refresh token belongs to a chain.');

        return $chainId->toString();
    }

    private function consumedRefreshTokens(string $chainId): int
    {
        return (int) $this->entityManager->getConnection()->fetchOne(
            'SELECT COUNT(*) FROM oauth_refresh_tokens WHERE chain_id = :chainId AND used_at IS NOT NULL',
            ['chainId' => $chainId],
        );
    }

    private function revokedRefreshTokens(string $chainId): int
    {
        return (int) $this->entityManager->getConnection()->fetchOne(
            'SELECT COUNT(*) FROM oauth_refresh_tokens WHERE chain_id = :chainId AND revoked',
            ['chainId' => $chainId],
        );
    }

    private function bus(): MessageBusInterface
    {
        return $this->service(MessageBusInterface::class);
    }

    /**
     * @template T of object
     * @param class-string<T> $id
     * @return T
     */
    private function service(string $id): object
    {
        $service = static::getContainer()->get($id);
        self::assertInstanceOf($id, $service);

        return $service;
    }
}
