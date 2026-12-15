<?php

declare(strict_types=1);

namespace App\Tests\Unit\Auth\Interface\Resource;

use App\Auth\Application\DTO\TokenResponseDTO;
use App\Auth\Domain\Model\OAuth\Client;
use App\Auth\Domain\Model\OAuth\ValueObject\ClientSecret;
use App\Auth\Domain\Model\User;
use App\Auth\Interface\Resource\ClientResource;
use App\Auth\Interface\Resource\TokenResource;
use App\Auth\Interface\Resource\UserResource;
use App\Shared\Domain\Model\Email;
use App\Shared\Domain\Model\Uuid;
use PHPUnit\Framework\TestCase;

final class ResourcesTest extends TestCase
{
    public function testUserResourceFrom(): void
    {
        $user = User::register(new Email('test@baander.app'), 'hashed', 'Alice');
        $result = UserResource::from($user);

        $this->assertArrayNotHasKey('uuid', $result);
        $this->assertNotContains($user->getId()->toString(), $result);
        $this->assertSame($user->getPublicId()->toString(), $result['publicId']);
        $this->assertSame('Alice', $result['name']);
        $this->assertSame('test@baander.app', $result['email']);
        $this->assertNull($result['emailVerifiedAt']);
        $this->assertArrayHasKey('createdAt', $result);
        $this->assertFalse($result['totpEnabled']);
        $this->assertTrue($result['hasPassword']);
    }

    public function testAGuestWithoutAPasswordSaysSo(): void
    {
        $result = UserResource::from(User::createGuest('Party guest', null));

        $this->assertFalse($result['hasPassword']);
        $this->assertArrayNotHasKey('hasPassword', UserResource::forDelegatedToken(User::createGuest('Party guest', null), ['profile', 'email']));
    }

    public function testUserResourceFromDomainBackwardCompat(): void
    {
        $user = User::register(new Email('test@baander.app'), 'hashed', 'Alice');
        $result = UserResource::fromDomain($user);

        $this->assertSame('Alice', $result['name']);
    }

    public function testTokenResourceFrom(): void
    {
        $dto = new TokenResponseDTO(accessToken: 'tok-123', refreshToken: 'ref-456', scopes: ['admin']);
        $result = TokenResource::from($dto);

        $this->assertSame('tok-123', $result['accessToken']);
        $this->assertSame('DPoP', $result['tokenType']);
        $this->assertSame(3600, $result['expiresIn']);
        $this->assertSame('ref-456', $result['refreshToken']);
    }

    public function testTokenResourceFromDtoBackwardCompat(): void
    {
        $dto = new TokenResponseDTO(accessToken: 'tok');
        $result = TokenResource::fromDto($dto);

        $this->assertSame('tok', $result['accessToken']);
    }

    public function testClientResourceFrom(): void
    {
        $client = Client::create('Test App', ['http://localhost'], secret: ClientSecret::fromString('secret'), confidential: true);
        $result = ClientResource::from($client);

        $this->assertArrayNotHasKey('uuid', $result);
        $this->assertNotContains($client->getId()->toString(), $result);
        $this->assertSame($client->getPublicId()->toString(), $result['publicId']);
        $this->assertSame('Test App', $result['name']);
        $this->assertArrayNotHasKey('secret', $result, 'A client secret is never listed.');
        $this->assertTrue($result['confidential']);
        $this->assertFalse($result['personalAccessClient']);
        $this->assertArrayHasKey('createdAt', $result);
    }

    public function testClientResourceFromPersonalAccessClient(): void
    {
        $client = Client::createPersonalAccess('CLI', Uuid::generate());
        $result = ClientResource::from($client);

        $this->assertArrayNotHasKey('secret', $result);
        $this->assertTrue($result['personalAccessClient']);
        $this->assertFalse($result['confidential']);
        $this->assertSame('["http:\\/\\/localhost"]', $result['redirect']);
        $this->assertSame($client->getCreatedAt()->format(\DateTimeInterface::ATOM), $result['createdAt']);
    }
}
