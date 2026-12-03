<?php

declare(strict_types=1);

namespace App\Tests\Unit\Auth\Infrastructure\Doctrine\Entity\OAuth;

use App\Auth\Domain\Model\OAuth\SignInGrant;
use App\Auth\Infrastructure\Doctrine\Entity\OAuth\AccessTokenEntity;
use App\Auth\Infrastructure\Doctrine\Entity\OAuth\ClientEntity;
use App\Auth\Infrastructure\Doctrine\Entity\UserEntity;
use App\Auth\Infrastructure\Security\OAuth\HmacAccessTokenSigningKey;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use Lcobucci\JWT\Encoding\JoseEncoder;
use Lcobucci\JWT\Token\Parser;
use Lcobucci\JWT\UnencryptedToken;
use League\OAuth2\Server\CryptKey;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/** The JWT the entity serializes to on the path a League grant would take. */
final class AccessTokenJwtTest extends TestCase
{
    private string $secret;
    private string $secretPath;

    protected function setUp(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'baander-jwt-');
        self::assertNotFalse($path);
        chmod($path, 0600);
        $this->secret = bin2hex(random_bytes(32));
        file_put_contents($path, $this->secret);
        $this->secretPath = $path;
    }

    protected function tearDown(): void
    {
        unlink($this->secretPath);
    }

    #[DataProvider('subjects')]
    public function testSignsIssuerAudienceAndIdentityClaimsWithTheConfiguredKey(bool $withUser): void
    {
        $client = new ClientEntity(new PublicId(), 'JWT client', '["https://baander.app/callback"]');
        $user = $withUser ? new UserEntity(new PublicId(), 'JWT user', 'jwt@baander.app', 'hashed', id: Uuid::generate()) : null;
        $expiry = new \DateTimeImmutable('+10 minutes');
        $entity = new AccessTokenEntity('jwt-token-identifier', $client, SignInGrant::AuthorizationCode, $user, scopes: ['profile', 'library:read'], expiresAt: $expiry);
        $entity->setSigningKey(new HmacAccessTokenSigningKey($this->secretPath));
        $entity->setResourceServerUri('https://baander.app');
        $entity->setDpopJkt(str_repeat('a', 43));

        $serialized = $entity->toString();
        $jwt = new Parser(new JoseEncoder())->parse($serialized);

        self::assertInstanceOf(UnencryptedToken::class, $jwt);
        self::assertSame('HS256', $jwt->headers()->get('alg'));
        self::assertSame('at+jwt', $jwt->headers()->get('typ'));
        self::assertTrue(hash_equals(hash_hmac('sha256', $jwt->payload(), $this->secret, true), $jwt->signature()->hash()));
        self::assertSame('https://baander.app', $jwt->claims()->get('iss'));
        self::assertSame(['https://baander.app'], $jwt->claims()->get('aud'));
        self::assertSame('jwt-token-identifier', $jwt->claims()->get('jti'));
        self::assertSame($user?->getPublicId()->toString() ?? $client->getPublicId()->toString(), $jwt->claims()->get('sub'));
        self::assertSame($client->getPublicId()->toString(), $jwt->claims()->get('client_id'));
        self::assertSame(['profile', 'library:read'], $jwt->claims()->get('scopes'));
        self::assertSame(['jkt' => str_repeat('a', 43)], $jwt->claims()->get('cnf'));
        self::assertSame($expiry->getTimestamp(), $jwt->claims()->get('exp')->getTimestamp());
        self::assertNotSame($entity->getIdentifier(), $serialized);
    }

    public function testUnconfiguredEntityCannotReturnAnOpaqueTokenAsAccessToken(): void
    {
        $entity = new AccessTokenEntity('opaque-token', new ClientEntity(new PublicId(), 'JWT client', '[]'), SignInGrant::AuthorizationCode);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Access token signing requires a key, audience and expiry.');
        $entity->toString();
    }

    /** The key a League grant hands to the entity signs nothing: without the configured signing key there is no token. */
    public function testTheKeyOfALeagueGrantDoesNotSignTheToken(): void
    {
        $rsa = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        self::assertNotFalse($rsa);
        self::assertTrue(openssl_pkey_export($rsa, $pem));
        $entity = new AccessTokenEntity('opaque-token', new ClientEntity(new PublicId(), 'JWT client', '[]'), SignInGrant::AuthorizationCode, expiresAt: new \DateTimeImmutable('+10 minutes'));
        $entity->setPrivateKey(new CryptKey($pem));
        $entity->setResourceServerUri('https://baander.app');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Access token signing requires a key, audience and expiry.');

        $entity->toString();
    }

    /** @return iterable<string, array{bool}> */
    public static function subjects(): iterable
    {
        yield 'user identity' => [true];
        yield 'client identity' => [false];
    }
}
