<?php

declare(strict_types=1);

namespace App\Tests\Unit\Auth\Infrastructure\Security\OAuth;

use App\Auth\Application\Http\AccessTokenAttributes;
use App\Auth\Application\Port\JwtGeneratorInterface;
use App\Auth\Domain\Model\OAuth\AccessToken;
use App\Auth\Domain\Model\OAuth\Client;
use App\Auth\Domain\Model\OAuth\SignInGrant;
use App\Auth\Domain\Model\OAuth\TokenId;
use App\Auth\Domain\Model\OAuth\TokenIssuance;
use App\Auth\Domain\Model\OAuth\ValueObject\Scope;
use App\Auth\Domain\Model\User;
use App\Auth\Domain\Repository\OAuth\AccessTokenRepositoryInterface as DomainTokens;
use App\Auth\Domain\Repository\OAuth\ClientRepositoryInterface;
use App\Auth\Domain\Repository\OAuth\TokenMetadataRepositoryInterface;
use App\Auth\Domain\Repository\UserRepositoryInterface;
use App\Auth\Infrastructure\Doctrine\Entity\OAuth\AccessTokenEntity;
use App\Auth\Infrastructure\Doctrine\Entity\OAuth\ClientEntity;
use App\Auth\Infrastructure\Doctrine\Entity\UserEntity;
use App\Auth\Infrastructure\Security\OAuth\AccessTokenSigningKey;
use App\Auth\Infrastructure\Security\OAuth\DpopAwareBearerTokenValidator;
use App\Auth\Infrastructure\Security\OAuth\JwtGenerator;
use App\Auth\Infrastructure\Security\OAuth\OAuth2Authenticator;
use App\Shared\Domain\Model\Email;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Tests\Fixtures\Auth\AuthenticationFailureMessages;
use Closure;
use DateTimeImmutable;
use League\OAuth2\Server\Exception\OAuthServerException;
use League\OAuth2\Server\Repositories\AccessTokenRepositoryInterface;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\NullLogger;
use Symfony\Bridge\PsrHttpMessage\Factory\PsrHttpFactory;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAuthenticationException;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;

/**
 * What access token validation accepts and refuses, whichever key signs the tokens.
 *
 * A subclass supplies one signing mode: the key production builds for it, and tokens signed
 * outside the code under test. Each refusal is an access-denied error of the
 * validator, which the API authenticator answers with 401 `AUTH_INVALID_TOKEN`.
 */
abstract class AccessTokenValidationParityTestCase extends TestCase
{
    protected const string ISSUER = 'https://baander.app';

    /** The signing key production builds for this mode. */
    abstract protected function signingKey(): AccessTokenSigningKey;

    /**
     * A JWT over the claims, signed with the key the validator holds.
     *
     * @param array<string, mixed> $claims
     */
    abstract protected function signed(array $claims): string;

    /**
     * A JWT over the claims, signed with a key of the same kind the validator does not hold.
     *
     * @param array<string, mixed> $claims
     */
    abstract protected function signedByAnotherKey(array $claims): string;

    /**
     * A JWT over the claims under the algorithm of the other signing mode, made from key
     * material an attacker could hold.
     *
     * @param array<string, mixed> $claims
     */
    abstract protected function signedUnderTheOtherAlgorithm(array $claims): string;

    public function testAnAcceptedTokenYieldsItsTokenIdClientIdUserIdAndScopes(): void
    {
        $claims = self::claims();

        $validated = $this->validate($this->bearer($this->signed($claims)));

        self::assertSame($claims['jti'], $validated->getAttribute('oauth_access_token_id'));
        self::assertSame($claims['client_id'], $validated->getAttribute('oauth_client_id'));
        self::assertSame($claims['sub'], $validated->getAttribute('oauth_user_id'));
        self::assertSame(['library', 'playlist'], $validated->getAttribute('oauth_scopes'));
        self::assertNull($validated->getAttribute('oauth_dpop_jkt'));
    }

    public function testATokenTheGeneratorIssuedIsAccepted(): void
    {
        $client = Client::create('Player', ['https://player.baander.app/callback']);
        $user = User::register(new Email('listener@baander.app'), 'hashed', 'Listener');
        $token = AccessToken::issue($client, SignInGrant::AuthorizationCode, $user, scopes: [new Scope('library')]);

        $validated = $this->validate($this->bearer($this->generator()->generate($token, 'proof-key-thumbprint')));

        self::assertSame($token->getTokenId()->toString(), $validated->getAttribute('oauth_access_token_id'));
        self::assertSame($client->getPublicId()->toString(), $validated->getAttribute('oauth_client_id'));
        self::assertSame($user->getPublicId()->toString(), $validated->getAttribute('oauth_user_id'));
        self::assertSame(['library'], $validated->getAttribute('oauth_scopes'));
        self::assertSame('proof-key-thumbprint', $validated->getAttribute('oauth_dpop_jkt'));
    }

    /** The entity a League grant would serialize emits the claims and header of a generated token. */
    public function testATokenTheLeagueEntitySerializesIsAcceptedLikeAGeneratedOne(): void
    {
        $client = new ClientEntity(new PublicId(), 'Player', '["https://player.baander.app/callback"]');
        $user = new UserEntity(new PublicId(), 'Listener', 'listener@baander.app', 'hashed', id: Uuid::generate());
        $entity = new AccessTokenEntity(TokenId::generate()->toString(), $client, SignInGrant::AuthorizationCode, $user, scopes: ['library'], expiresAt: new DateTimeImmutable('+10 minutes'));
        $entity->setSigningKey($this->signingKey());
        $entity->setResourceServerUri(self::ISSUER);
        $entity->setDpopJkt('proof-key-thumbprint');
        $generated = $this->generator()->generate(AccessToken::issue(Client::create('Player', ['https://player.baander.app/callback']), SignInGrant::AuthorizationCode));

        $jwt = $entity->toString();
        $validated = $this->validate($this->bearer($jwt));

        self::assertSame(explode('.', $generated)[0], explode('.', $jwt)[0], 'Both carry the same header.');
        self::assertSame($entity->getTokenId(), $validated->getAttribute('oauth_access_token_id'));
        self::assertSame($client->getPublicId()->toString(), $validated->getAttribute('oauth_client_id'));
        self::assertSame($user->getPublicId()->toString(), $validated->getAttribute('oauth_user_id'));
        self::assertSame(['library'], $validated->getAttribute('oauth_scopes'));
        self::assertSame('proof-key-thumbprint', $validated->getAttribute('oauth_dpop_jkt'));
    }

    public function testTheClientIdComesFromItsOwnClaimAndTheAudienceMayBeAList(): void
    {
        $claims = self::claims(['aud' => ['https://other.baander.app', self::ISSUER]]);

        $validated = $this->validate($this->bearer($this->signed($claims)));

        self::assertSame($claims['client_id'], $validated->getAttribute('oauth_client_id'));
    }

    public function testABoundTokenExposesItsKeyThumbprint(): void
    {
        $validated = $this->validate($this->bearer($this->signed(self::claims(['cnf' => ['jkt' => 'bound-key-thumbprint']]))));

        self::assertSame('bound-key-thumbprint', $validated->getAttribute('oauth_dpop_jkt'));
    }

    /** A token is valid from the second it was issued in: no leeway is needed for it, and none is given. */
    public function testATokenIssuedThisSecondIsAccepted(): void
    {
        $now = time();
        $claims = self::claims(['iat' => $now, 'nbf' => $now]);

        self::assertSame($claims['jti'], $this->validate($this->bearer($this->signed($claims)))->getAttribute('oauth_access_token_id'));
    }

    /** The validity check passes a token that names no expiry; its stored row decides. */
    public function testATokenWithoutAnExpiryClaimIsAcceptedWhileItsRowIsLive(): void
    {
        $claims = self::claims(['exp' => null]);

        self::assertSame($claims['jti'], $this->validate($this->bearer($this->signed($claims)))->getAttribute('oauth_access_token_id'));
    }

    /** @return iterable<string, array{Closure(int): array<string, mixed>}> claim overrides, given the current time */
    public static function refusedClaims(): iterable
    {
        yield 'expired a second ago' => [static fn (int $now): array => ['exp' => $now - 1]];
        yield 'expiring this second' => [static fn (int $now): array => ['exp' => $now]];
        yield 'not valid for another 30 seconds' => [static fn (int $now): array => ['nbf' => $now + 30]];
        yield 'issued 30 seconds ahead' => [static fn (int $now): array => ['iat' => $now + 30]];
        yield 'no issuer' => [static fn (): array => ['iss' => null]];
        yield 'another issuer' => [static fn (): array => ['iss' => 'https://other.baander.app']];
        yield 'another audience' => [static fn (): array => ['aud' => 'https://other.baander.app']];
        yield 'a list of other audiences' => [static fn (): array => ['aud' => ['https://other.baander.app']]];
        yield 'no audience' => [static fn (): array => ['aud' => null]];
        yield 'an empty audience list' => [static fn (): array => ['aud' => []]];
        yield 'an empty audience' => [static fn (): array => ['aud' => '']];
        yield 'an audience list with a number' => [static fn (): array => ['aud' => [self::ISSUER, 42]]];
        yield 'an audience object' => [static fn (): array => ['aud' => ['resource' => self::ISSUER]]];
        yield 'a client identifier that is a number' => [static fn (): array => ['client_id' => 42]];
        yield 'an empty client identifier' => [static fn (): array => ['client_id' => '']];
    }

    /** @param Closure(int): array<string, mixed> $overrides */
    #[DataProvider('refusedClaims')]
    public function testACorrectlySignedTokenWithTheseClaimsIsRefused(Closure $overrides): void
    {
        $now = time();
        $claims = self::claims($overrides($now));

        $this->assertRefused('Bearer ' . $this->signed($claims));
    }

    public function testARevokedTokenIsRefusedAndAnotherIsNot(): void
    {
        $revoked = self::claims();
        $live = self::claims();
        $tokens = $this->createStub(AccessTokenRepositoryInterface::class);
        $tokens->method('isAccessTokenRevoked')->willReturnCallback(static fn (string $tokenId): bool => $tokenId === $revoked['jti']);

        $this->assertRefused('Bearer ' . $this->signed($revoked), $tokens);
        self::assertSame($live['jti'], $this->validate($this->bearer($this->signed($live)), $tokens)->getAttribute('oauth_access_token_id'));
    }

    public function testATokenSignedByAnotherKeyIsRefused(): void
    {
        $this->assertRefused('Bearer ' . $this->signedByAnotherKey(self::claims()));
    }

    public function testATokenUnderTheOtherAlgorithmIsRefused(): void
    {
        $this->assertRefused('Bearer ' . $this->signedUnderTheOtherAlgorithm(self::claims()));
    }

    public function testAnUnsignedTokenIsRefused(): void
    {
        $unsigned = self::encode(['alg' => 'none', 'typ' => 'JWT']) . '.' . self::encode(self::claims()) . '.';

        $this->assertRefused('Bearer ' . $unsigned);
    }

    /** The signature of one token does not carry over to the claims of another. */
    public function testAValidSignatureOverOtherClaimsIsRefused(): void
    {
        [$header, , $signature] = explode('.', $this->signed(self::claims()));

        $this->assertRefused('Bearer ' . $header . '.' . self::encode(self::claims()) . '.' . $signature);
    }

    /** Revocation finds a presented token by its `jti`, which only a token this key signed has, expired or not. */
    public function testOnlyATokenTheKeySignedHasATokenId(): void
    {
        $key = $this->signingKey();
        $live = self::claims();
        $expired = self::claims(['exp' => time() - 3600]);

        self::assertSame($live['jti'], $key->tokenIdOf($this->signed($live)));
        self::assertSame($expired['jti'], $key->tokenIdOf($this->signed($expired)));
        self::assertNull($key->tokenIdOf($this->signedByAnotherKey($live)));
        self::assertNull($key->tokenIdOf($this->signedUnderTheOtherAlgorithm($live)));
        self::assertNull($key->tokenIdOf('not-a-jwt'));
        self::assertNull($key->tokenIdOf(''));
    }

    /** @return iterable<string, array{string}> */
    public static function authorizationsWithoutAToken(): iterable
    {
        yield 'a string that is no JWT' => ['Bearer not-a-jwt'];
        yield 'three segments that decode to nothing' => ['Bearer a.b.c'];
        yield 'the scheme alone' => ['Bearer '];
    }

    #[DataProvider('authorizationsWithoutAToken')]
    public function testAnAuthorizationThatCarriesNoTokenIsRefused(string $authorization): void
    {
        $this->assertRefused($authorization);
    }

    public function testARequestWithoutAnAuthorizationHeaderIsRefused(): void
    {
        try {
            $this->validate(new ServerRequest('GET', self::ISSUER . '/api/auth/me'));
            self::fail('A request without an Authorization header must be refused.');
        } catch (OAuthServerException $refusal) {
            self::assertSame('access_denied', $refusal->getErrorType());
        }
    }

    /** Only the header carries a token: a request attribute of the same name authenticates nothing. */
    public function testATokenInARequestAttributeIsNotRead(): void
    {
        $request = new ServerRequest('GET', self::ISSUER . '/api/auth/me')->withAttribute('Authorization', 'Bearer ' . $this->signed(self::claims()));

        try {
            $this->validate($request);
            self::fail('A request without an Authorization header must be refused.');
        } catch (OAuthServerException $refusal) {
            self::assertSame('access_denied', $refusal->getErrorType());
        }
    }

    /** The validator names no client for such a token, and the authenticator refuses it. */
    public function testATokenWithoutAClientIdentifierDoesNotAuthenticate(): void
    {
        $this->assertAnswers401($this->request('Bearer ' . $this->signed(self::claims(['client_id' => null]))));
    }

    public function testAnAuthenticatedRequestCarriesTheTokensIdentity(): void
    {
        $claims = self::claims();
        $request = $this->request('Bearer ' . $this->signed($claims));

        $passport = $this->authenticator()->authenticate($request);

        self::assertSame($claims['sub'], $passport->getBadge(UserBadge::class)?->getUserIdentifier());
        self::assertSame($claims['jti'], $request->attributes->get(AccessTokenAttributes::TOKEN_ID));
        self::assertSame($claims['client_id'], $request->attributes->get(AccessTokenAttributes::CLIENT_ID));
        self::assertSame(['library', 'playlist'], $request->attributes->get(AccessTokenAttributes::SCOPES));
    }

    /** A bound token is accepted under the DPoP scheme only; its proof is checked after authentication. */
    public function testABoundTokenAuthenticatesUnderTheDpopSchemeAndNotAsABearerToken(): void
    {
        $claims = self::claims(['cnf' => ['jkt' => 'bound-key-thumbprint']]);
        $jwt = $this->signed($claims);
        $underDpop = $this->request('DPoP ' . $jwt);

        $this->authenticator()->authenticate($underDpop);

        self::assertSame($claims['jti'], $underDpop->attributes->get(AccessTokenAttributes::TOKEN_ID));
        $this->assertAnswers401($this->request('Bearer ' . $jwt));
    }

    /**
     * The claims of a token that validates, with the overrides merged over them; a null
     * override removes the claim.
     *
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    protected static function claims(array $overrides = []): array
    {
        $now = time();

        return array_filter([
            'iss' => self::ISSUER,
            'aud' => self::ISSUER,
            'jti' => TokenId::generate()->toString(),
            'sub' => (new PublicId())->toString(),
            'client_id' => (new PublicId())->toString(),
            'scopes' => ['library', 'playlist'],
            'iat' => $now,
            'nbf' => $now,
            'exp' => $now + 600,
            ...$overrides,
        ], static fn (mixed $value): bool => $value !== null);
    }

    /** @param array<array-key, mixed> $segment */
    protected static function encode(array $segment): string
    {
        return self::base64Url(json_encode($segment, JSON_THROW_ON_ERROR));
    }

    protected static function base64Url(string $bytes): string
    {
        $base64 = base64_encode($bytes);

        return rtrim(strtr($base64, '+/', '-_'), '=');
    }

    /** The validator's refusal is an access-denied error, and the authenticator answers it with 401 `AUTH_INVALID_TOKEN`. */
    private function assertRefused(string $authorization, ?AccessTokenRepositoryInterface $tokens = null): void
    {
        try {
            $this->validate(new ServerRequest('GET', self::ISSUER . '/api/auth/me', ['Authorization' => $authorization]), $tokens);
            self::fail('The token must be refused.');
        } catch (OAuthServerException $refusal) {
            self::assertSame('access_denied', $refusal->getErrorType());
        }

        $this->assertAnswers401($this->request($authorization), $tokens);
    }

    private function assertAnswers401(Request $request, ?AccessTokenRepositoryInterface $tokens = null): void
    {
        $authenticator = $this->authenticator($tokens);

        try {
            $authenticator->authenticate($request);
            self::fail('The token must not authenticate.');
        } catch (CustomUserMessageAuthenticationException $exception) {
            $response = $authenticator->onAuthenticationFailure($request, $exception);
            self::assertSame(401, $response->getStatusCode());
            self::assertSame(
                ['error' => ['message' => 'Invalid or expired token.', 'code' => 'AUTH_INVALID_TOKEN']],
                json_decode((string) $response->getContent(), true),
            );
        }
    }

    private function validate(ServerRequestInterface $request, ?AccessTokenRepositoryInterface $tokens = null): ServerRequestInterface
    {
        return $this->validator($tokens ?? $this->liveTokens())->validateAuthorization($request);
    }

    private function authenticator(?AccessTokenRepositoryInterface $tokens = null): OAuth2Authenticator
    {
        $issuances = $this->createStub(DomainTokens::class);
        $issuances->method('currentIssuance')->willReturn(new TokenIssuance(SignInGrant::AuthorizationCode, 0));
        $factory = new Psr17Factory();

        return new OAuth2Authenticator(
            $this->validator($tokens ?? $this->liveTokens()),
            $this->createStub(UserRepositoryInterface::class),
            new PsrHttpFactory($factory, $factory, $factory, $factory),
            new NullLogger(),
            $this->createStub(TokenMetadataRepositoryInterface::class),
            AuthenticationFailureMessages::create(),
            $this->createStub(ClientRepositoryInterface::class),
            $issuances,
            'baander_web_spa_00001',
        );
    }

    private function validator(AccessTokenRepositoryInterface $tokens): DpopAwareBearerTokenValidator
    {
        return new DpopAwareBearerTokenValidator($this->signingKey(), $tokens, new NativeClock(), self::ISSUER);
    }

    private function generator(): JwtGeneratorInterface
    {
        return new JwtGenerator($this->signingKey(), self::ISSUER);
    }

    private function liveTokens(): AccessTokenRepositoryInterface
    {
        $tokens = $this->createStub(AccessTokenRepositoryInterface::class);
        $tokens->method('isAccessTokenRevoked')->willReturn(false);

        return $tokens;
    }

    private function bearer(string $jwt): ServerRequest
    {
        return new ServerRequest('GET', self::ISSUER . '/api/auth/me', ['Authorization' => 'Bearer ' . $jwt]);
    }

    private function request(string $authorization): Request
    {
        $request = Request::create(self::ISSUER . '/api/auth/me');
        $request->headers->set('Authorization', $authorization);

        return $request;
    }
}
