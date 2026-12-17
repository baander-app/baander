<?php

declare(strict_types=1);

namespace App\Tests\Functional\Auth;

use App\Auth\Application\Command\OAuth\CreateAuthorizationCodeCommand;
use App\Auth\Application\Command\OAuth\ExchangeAuthorizationCodeCommand;
use App\Auth\Application\Command\OAuth\ExchangeRefreshTokenCommand;
use App\Auth\Application\Command\OAuth\IssueTokenCommand;
use App\Auth\Application\Command\OAuth\PushAuthorizationRequestCommand;
use App\Auth\Application\Command\User\DisableUserCommand;
use App\Auth\Application\Command\User\EnableUserCommand;
use App\Auth\Application\DTO\AuthorizationResponseDTO;
use App\Auth\Application\DTO\ClientCredentials;
use App\Auth\Application\DTO\PushedAuthorizationRequestDTO;
use App\Auth\Application\DTO\TokenResponseDTO;
use App\Auth\Application\DTO\WebSocketIdentity;
use App\Auth\Application\Exception\OAuthProtocolException;
use App\Auth\Application\Exception\WebSocketTicketRejectedException;
use App\Auth\Application\Port\WebSocketTicketIssuerInterface;
use App\Auth\Application\Port\WebSocketTicketRedeemerInterface;
use App\Auth\Application\Service\WebSocketOriginPolicy;
use App\Auth\Domain\Model\OAuth\Client;
use App\Auth\Domain\Model\OAuth\SignInGrant;
use App\Auth\Domain\Model\User;
use App\Auth\Domain\Repository\OAuth\AccessTokenRepositoryInterface;
use App\Auth\Domain\Repository\OAuth\ClientRepositoryInterface;
use App\Auth\Domain\Repository\OAuth\TokenMetadataRepositoryInterface;
use App\Auth\Infrastructure\Security\OAuth\DpopAwareBearerTokenValidator;
use App\Auth\Infrastructure\Security\OAuth\OAuth2Authenticator;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Infrastructure\Security\WsTicketAuthenticator;
use App\Tests\Fixtures\Auth\AuthenticationFailureMessages;
use App\Tests\Functional\TestCase;
use Psr\Log\NullLogger;
use Symfony\Bridge\PsrHttpMessage\HttpMessageFactoryInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Security\Core\Exception\AuthenticationException;

/**
 * Disabling an account ends its sessions at once: API requests, WebSocket
 * handshakes and refreshes with tokens issued before the disable are refused.
 *
 * The test firewall swaps in TestAuthenticator, so the production authenticators
 * are built from the container's services and driven directly.
 */
final class DisabledUserAccessTest extends TestCase
{
    /** A JWK SHA-256 thumbprint, which a pushed authorization request binds its code to. */
    private const string DPOP_JKT = 'NzbLsXh8uDCcd-6MNwXF4W_7noWXFZAfHkxZsRGC9Xs';

    /** @var array<string, string> client UUIDs by public ID */
    private array $clientUuids = [];

    protected function setUp(): void
    {
        parent::setUp();
        static::getContainer()->set(WebSocketOriginPolicy::class, new WebSocketOriginPolicy('https://baander.app'));
    }

    public function testDisablingEndsEverySessionWithinOneRequest(): void
    {
        $user = $this->createTestUser();
        $clientPublicId = $this->createPersonalAccessClient($user);
        $tokens = $this->refresh($clientPublicId, $this->issueTokens($user, $clientPublicId)->getRefreshToken());

        self::assertSame(Response::HTTP_OK, $this->accessTokenStatus($tokens->getAccessToken()));
        $ticket = $this->webSocketTicket($user, $tokens->getAccessToken());
        self::assertSame($user->getId()->toString(), $this->webSocketUserId($ticket));
        $pendingTicket = $this->webSocketTicket($user, $tokens->getAccessToken());

        $this->bus()->dispatch(new DisableUserCommand($user->getEmail()));

        self::assertSame(Response::HTTP_UNAUTHORIZED, $this->accessTokenStatus($tokens->getAccessToken()));
        self::assertNull($this->webSocketUserId($pendingTicket), 'Disabling the account invalidates a ticket issued before the disable.');
        self::assertSame('invalid_grant', $this->refreshError($clientPublicId, $tokens->getRefreshToken()));
        self::assertSame(['access' => 0, 'refresh' => 0], $this->activeTokenCounts($user));
    }

    /**
     * A guest whose expiry passed is refused before the sweep disables the account: no new
     * ticket is issued, and a ticket issued before the expiry is not redeemed.
     */
    public function testAGuestWhoseExpiryPassedGetsNoWebSocketTicket(): void
    {
        $user = $this->createTestUser();
        $clientPublicId = $this->createPersonalAccessClient($user);
        $tokens = $this->refresh($clientPublicId, $this->issueTokens($user, $clientPublicId)->getRefreshToken());
        $pendingTicket = $this->webSocketTicket($user, $tokens->getAccessToken());

        $this->entityManager->getConnection()->executeStatement(
            "UPDATE users SET guest = true, guest_expires_at = now() - interval '1 minute' WHERE id = ?",
            [$user->getId()->toString()],
        );
        $this->entityManager->clear();

        try {
            $this->webSocketTicket($user, $tokens->getAccessToken());
            self::fail('An expired guest must get no WebSocket ticket.');
        } catch (WebSocketTicketRejectedException) {
        }
        self::assertNull($this->webSocketUserId($pendingTicket));
    }

    public function testDisablingADisabledUserSucceedsWithoutChange(): void
    {
        $user = $this->createTestUser();
        $this->bus()->dispatch(new DisableUserCommand($user->getEmail()));
        $disabledAt = $this->storedUser($user)->getUpdatedAt();

        $this->bus()->dispatch(new DisableUserCommand($user->getPublicId()->toString()));

        $stored = $this->storedUser($user);
        self::assertTrue($stored->isDisabled());
        self::assertEquals($disabledAt, $stored->getUpdatedAt());
    }

    public function testEnablingDoesNotRestoreRevokedTokens(): void
    {
        $user = $this->createTestUser();
        $clientPublicId = $this->createPersonalAccessClient($user);
        $tokens = $this->issueTokens($user, $clientPublicId);

        $this->bus()->dispatch(new DisableUserCommand($user->getEmail()));
        $this->bus()->dispatch(new EnableUserCommand($user->getEmail()));

        self::assertFalse($this->storedUser($user)->isDisabled());
        self::assertSame(Response::HTTP_UNAUTHORIZED, $this->accessTokenStatus($tokens->getAccessToken()));
        self::assertSame('invalid_grant', $this->refreshError($clientPublicId, $tokens->getRefreshToken()));

        // Signing in again issues a working pair.
        $fresh = $this->issueTokens($user, $clientPublicId);
        self::assertSame(Response::HTTP_OK, $this->accessTokenStatus($fresh->getAccessToken()));
    }

    public function testAnAuthorizationCodeIssuedBeforeADisableCannotBeExchanged(): void
    {
        // RFC 7636 appendix B.
        $verifier = 'dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk';
        $challenge = 'E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM';
        $redirectUri = 'https://player.baander.app/callback';
        $user = $this->createTestUser();
        $client = Client::create('Disabled user player', [$redirectUri]);
        $this->service(ClientRepositoryInterface::class)->saveClient($client);
        $clientId = $client->getPublicId()->toString();

        $pushed = $this->bus()
            ->dispatch(new PushAuthorizationRequestCommand(new ClientCredentials($clientId), 'code', $redirectUri, ['library'], null, $challenge, 'S256', null, self::DPOP_JKT))
            ->last(HandledStamp::class)?->getResult();
        self::assertInstanceOf(PushedAuthorizationRequestDTO::class, $pushed);
        $authorization = $this->bus()
            ->dispatch(new CreateAuthorizationCodeCommand($user->getId(), $clientId, $pushed->requestUri, 0))
            ->last(HandledStamp::class)?->getResult();
        self::assertInstanceOf(AuthorizationResponseDTO::class, $authorization);
        self::assertIsString($authorization->code);

        $this->bus()->dispatch(new DisableUserCommand($user->getEmail()));
        $this->entityManager->clear();

        try {
            $this->bus()->dispatch(new ExchangeAuthorizationCodeCommand(new ClientCredentials($clientId), $authorization->code, $redirectUri, $verifier, self::DPOP_JKT));
            self::fail('The authorization code of a disabled user must not be exchangeable.');
        } catch (HandlerFailedException $exception) {
            $cause = $exception->getPrevious();
            self::assertInstanceOf(OAuthProtocolException::class, $cause);
            self::assertSame('invalid_grant', $cause->error);
        }
        self::assertSame(['access' => 0, 'refresh' => 0], $this->activeTokenCounts($user));
    }

    /**
     * Disabling advances the account's credential epoch, so an authorization code approved
     * before the disable stays unusable after the account is enabled again.
     */
    public function testAnAuthorizationCodeIssuedBeforeADisableIsRefusedAfterTheAccountIsEnabledAgain(): void
    {
        // RFC 7636 appendix B.
        $verifier = 'dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk';
        $challenge = 'E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM';
        $redirectUri = 'https://player.baander.app/callback';
        $user = $this->createTestUser();
        $client = Client::create('Re-enabled user player', [$redirectUri]);
        $this->service(ClientRepositoryInterface::class)->saveClient($client);
        $clientId = $client->getPublicId()->toString();
        $epoch = $this->credentialEpoch($user);

        $pushed = $this->bus()
            ->dispatch(new PushAuthorizationRequestCommand(new ClientCredentials($clientId), 'code', $redirectUri, ['library'], null, $challenge, 'S256', null, self::DPOP_JKT))
            ->last(HandledStamp::class)?->getResult();
        self::assertInstanceOf(PushedAuthorizationRequestDTO::class, $pushed);
        $authorization = $this->bus()
            ->dispatch(new CreateAuthorizationCodeCommand($user->getId(), $clientId, $pushed->requestUri, $epoch))
            ->last(HandledStamp::class)?->getResult();
        self::assertInstanceOf(AuthorizationResponseDTO::class, $authorization);
        self::assertIsString($authorization->code);

        $this->bus()->dispatch(new DisableUserCommand($user->getEmail()));
        $this->bus()->dispatch(new EnableUserCommand($user->getEmail()));
        $this->entityManager->clear();

        self::assertSame($epoch + 1, $this->credentialEpoch($user), 'Disabling advances the credential epoch once.');
        try {
            $this->bus()->dispatch(new ExchangeAuthorizationCodeCommand(new ClientCredentials($clientId), $authorization->code, $redirectUri, $verifier, self::DPOP_JKT));
            self::fail('An authorization code approved before the disable must not be exchangeable after the enable.');
        } catch (HandlerFailedException $exception) {
            $cause = $exception->getPrevious();
            self::assertInstanceOf(OAuthProtocolException::class, $cause);
            self::assertSame('invalid_grant', $cause->error);
        }
        self::assertSame(['access' => 0, 'refresh' => 0], $this->activeTokenCounts($user));
    }

    private function credentialEpoch(User $user): int
    {
        return (int) $this->entityManager->getConnection()->fetchOne(
            'SELECT credential_epoch FROM users WHERE id = :userId',
            ['userId' => $user->getId()->toString()],
        );
    }

    /** The response the production access token authenticator gives a DPoP-bound token presented under its scheme: 200 lets the request through. */
    private function accessTokenStatus(string $accessToken): int
    {
        $spaClientId = static::getContainer()->getParameter('auth.spa_client_id');
        self::assertIsString($spaClientId);
        $authenticator = new OAuth2Authenticator(
            $this->service(DpopAwareBearerTokenValidator::class),
            $this->userRepository,
            $this->service(HttpMessageFactoryInterface::class),
            new NullLogger(),
            $this->service(TokenMetadataRepositoryInterface::class),
            AuthenticationFailureMessages::create(),
            $this->service(ClientRepositoryInterface::class),
            $this->service(AccessTokenRepositoryInterface::class),
            $spaClientId,
        );

        $request = Request::create('https://baander.app/api/auth/me');
        $request->headers->set('Authorization', 'DPoP ' . $accessToken);
        self::assertTrue($authenticator->supports($request));

        try {
            $authenticator->authenticate($request)->getUser();
        } catch (AuthenticationException $exception) {
            return $authenticator->onAuthenticationFailure($request, $exception)->getStatusCode();
        }

        return Response::HTTP_OK;
    }

    private function webSocketTicket(User $user, string $accessToken): string
    {
        $payload = explode('.', $accessToken)[1];
        $claims = json_decode((string) base64_decode(strtr($payload, '-_', '+/'), true), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsString($claims['jti']);

        return $this->service(WebSocketTicketIssuerInterface::class)->issue(
            new WebSocketIdentity($user->getId()->toString(), $claims['jti'], true, []), 'https://baander.app',
        )->ticket;
    }

    private function webSocketUserId(string $ticket): ?string
    {
        $authenticator = new WsTicketAuthenticator($this->service(WebSocketTicketRedeemerInterface::class));

        $request = new \Swoole\Http\Request();
        $request->header = ['origin' => 'https://baander.app'];
        $request->server = ['request_method' => 'GET', 'request_uri' => '/api/ws', 'query_string' => 'ticket=' . $ticket];

        return $authenticator->authenticate($request)['user_id'] ?? null;
    }

    private function refresh(string $clientPublicId, ?string $refreshToken): TokenResponseDTO
    {
        $result = $this->bus()
            ->dispatch(new ExchangeRefreshTokenCommand(new ClientCredentials($clientPublicId), $refreshToken, self::DPOP_JKT))
            ->last(HandledStamp::class)?->getResult();
        self::assertInstanceOf(TokenResponseDTO::class, $result);

        return $result;
    }

    /** The OAuth error the token endpoint answers a refresh with. */
    private function refreshError(string $clientPublicId, ?string $refreshToken): string
    {
        try {
            $this->refresh($clientPublicId, $refreshToken);
        } catch (HandlerFailedException $exception) {
            $cause = $exception->getPrevious();
            self::assertInstanceOf(OAuthProtocolException::class, $cause);

            return $cause->error;
        }

        self::fail('The refresh token must not be redeemable.');
    }

    /** @return array{access: int, refresh: int} */
    private function activeTokenCounts(User $user): array
    {
        $connection = $this->entityManager->getConnection();
        $userId = $user->getId()->toString();

        return [
            'access' => (int) $connection->fetchOne(
                'SELECT COUNT(*) FROM oauth_access_tokens WHERE user_id = :userId AND revoked = FALSE',
                ['userId' => $userId],
            ),
            'refresh' => (int) $connection->fetchOne(
                'SELECT COUNT(*) FROM oauth_refresh_tokens r JOIN oauth_access_tokens a ON a.id = r.access_token_id
                  WHERE a.user_id = :userId AND r.revoked = FALSE',
                ['userId' => $userId],
            ),
        ];
    }

    /** Creates a public personal access client of the user and returns its public ID. */
    private function createPersonalAccessClient(User $user): string
    {
        $data = $this->assertJsonResponse(
            $this->authenticatedRequest('POST', '/api/oauth/clients/', $user, ['name' => 'Member CLI']),
            201,
            'data',
        );
        $this->clientUuids[$data['data']['publicId']] = static::getContainer()->get(ClientRepositoryInterface::class)->findClientByPublicId(PublicId::fromString($data['data']['publicId']))->getId()->toString();

        return $data['data']['publicId'];
    }

    /** Issues a pair as a sign-in that verified the user's credentials just now, under the current credential epoch. */
    private function issueTokens(User $user, string $clientPublicId): TokenResponseDTO
    {
        $result = $this->bus()
            ->dispatch(new IssueTokenCommand(Uuid::fromString($this->clientUuids[$clientPublicId]), $user->getId(), self::DPOP_JKT, $this->credentialEpoch($user), SignInGrant::AuthorizationCode))
            ->last(HandledStamp::class)?->getResult();
        self::assertInstanceOf(TokenResponseDTO::class, $result);

        return $result;
    }

    private function storedUser(User $user): User
    {
        $this->entityManager->clear();
        $stored = $this->userRepository->findByUuid($user->getId());
        self::assertNotNull($stored);

        return $stored;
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
