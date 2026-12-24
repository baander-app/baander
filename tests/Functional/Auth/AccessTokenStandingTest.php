<?php

declare(strict_types=1);

namespace App\Tests\Functional\Auth;

use App\Auth\Domain\Model\OAuth\AccessToken;
use App\Auth\Domain\Model\OAuth\Client;
use App\Auth\Domain\Model\OAuth\SignInGrant;
use App\Auth\Domain\Model\OAuth\TokenId;
use App\Auth\Domain\Model\OAuth\TokenMetadata;
use App\Auth\Domain\Model\OAuth\TokenStanding;
use App\Auth\Domain\Model\User;
use App\Auth\Domain\Repository\OAuth\AccessTokenRepositoryInterface;
use App\Auth\Domain\Repository\OAuth\ClientRepositoryInterface;
use App\Auth\Domain\Repository\OAuth\TokenMetadataRepositoryInterface;
use App\Tests\Functional\TestCase;
use Closure;
use DateInterval;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;

/** What storage says about an access token a request presents, in the one read the authenticator makes of it. */
final class AccessTokenStandingTest extends TestCase
{
    private const int CREDENTIAL_EPOCH = 3;

    public function testALiveTokenOfADelegatedClientReportsHowItWasIssued(): void
    {
        $token = $this->store();

        self::assertEquals(new TokenStanding(SignInGrant::DeviceCode, self::CREDENTIAL_EPOCH), $this->standing($token));
    }

    public function testATokenThatNeverExpiresStands(): void
    {
        $token = $this->store(ttl: null);

        self::assertInstanceOf(TokenStanding::class, $this->standing($token, new DateTimeImmutable('+10 years')));
    }

    public function testATokenWithoutAUserHasNoCredentialsToChange(): void
    {
        $token = $this->store(user: null);

        self::assertFalse($this->standing($token)?->credentialsChanged);
    }

    public function testABoundTokenReportsItsFingerprint(): void
    {
        $token = $this->store();
        $this->service(TokenMetadataRepositoryInterface::class)->save(TokenMetadata::create($token->getId(), clientFingerprint: 'living-room'));

        self::assertSame('living-room', $this->standing($token)?->clientFingerprint);
    }

    /** @return iterable<string, array{Closure(): Client, bool}> */
    public static function clients(): iterable
    {
        yield 'web app' => [static fn (): Client => Client::create('Web app', ['https://baander.app/callback'], firstParty: true), true];
        yield 'first-party device' => [static fn (): Client => Client::create('First-party device', [], firstParty: true, deviceClient: true), true];
        yield 'revoked web app' => [static function (): Client {
            $client = Client::create('Revoked web app', ['https://baander.app/callback'], firstParty: true);
            $client->revoke();

            return $client;
        }, true];
        yield 'personal access client' => [static fn (): Client => Client::createPersonalAccess('Personal access'), false];
        yield 'public client' => [static fn (): Client => Client::registerPublic('Public client', ['https://player.baander.app/callback']), false];
        yield 'device client' => [static fn (): Client => Client::registerDevice('Living room TV'), false];
    }

    /** @param Closure(): Client $create */
    #[DataProvider('clients')]
    public function testOnlyAFirstPartyClientIsNamed(Closure $create, bool $firstParty): void
    {
        $client = $create();
        $standing = $this->standing($this->store(client: $client));

        self::assertInstanceOf(TokenStanding::class, $standing);
        self::assertSame($firstParty ? $client->getPublicId()->toString() : null, $standing->firstPartyClientId);
    }

    /** @return iterable<string, array{string, ?bool}> the statement that changes storage, and whether the credentials then count as changed; null for a token that no longer stands */
    public static function changes(): iterable
    {
        yield 'revoked' => ['UPDATE oauth_access_tokens SET revoked = TRUE WHERE id = :token', null];
        yield 'expired' => ["UPDATE oauth_access_tokens SET expires_at = clock_timestamp() - interval '1 second' WHERE id = :token", null];
        yield 'deleted' => ['DELETE FROM oauth_access_tokens WHERE id = :token', null];
        yield 'credentials changed' => ['UPDATE users SET credential_epoch = credential_epoch + 1 WHERE id = (SELECT user_id FROM oauth_access_tokens WHERE id = :token)', true];
        yield 'account disabled' => ['UPDATE users SET disabled = TRUE WHERE id = (SELECT user_id FROM oauth_access_tokens WHERE id = :token)', false];
    }

    /** The entity manager still holds the token as it was issued, which must not answer for the row. */
    #[DataProvider('changes')]
    public function testAChangeInStorageCountsAtOnce(string $sql, ?bool $credentialsChanged): void
    {
        $token = $this->store();
        $issued = $this->standing($token);
        self::assertFalse($issued?->credentialsChanged);

        $this->entityManager->getConnection()->executeStatement($sql, ['token' => $token->getId()->toString()]);

        self::assertSame($credentialsChanged, $this->standing($token)?->credentialsChanged);
    }

    public function testAnUnknownTokenHasNoStanding(): void
    {
        self::assertNull($this->service(AccessTokenRepositoryInterface::class)->standingOf(TokenId::generate(), new DateTimeImmutable()));
    }

    private function store(?Client $client = null, User|false|null $user = false, ?DateInterval $ttl = new DateInterval('PT10M')): AccessToken
    {
        $client ??= Client::registerDevice('Living room TV');
        $this->service(ClientRepositoryInterface::class)->saveClient($client);
        if ($user === false) {
            $user = $this->createTestUser();
            $this->entityManager->getConnection()->executeStatement(
                'UPDATE users SET credential_epoch = :epoch WHERE id = :id',
                ['epoch' => self::CREDENTIAL_EPOCH, 'id' => $user->getId()->toString()],
            );
        }
        $token = AccessToken::issue($client, SignInGrant::DeviceCode, $user, ttl: $ttl, credentialEpoch: self::CREDENTIAL_EPOCH);
        $this->service(AccessTokenRepositoryInterface::class)->save($token);

        return $token;
    }

    private function standing(AccessToken $token, DateTimeImmutable $at = new DateTimeImmutable()): ?TokenStanding
    {
        return $this->service(AccessTokenRepositoryInterface::class)->standingOf($token->getTokenId(), $at);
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
