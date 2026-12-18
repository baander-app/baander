<?php

declare(strict_types=1);

namespace App\Tests\Unit\Auth\Application\Service;

use App\Auth\Application\Exception\AccountAccessEndedException;
use App\Auth\Application\Exception\CredentialsChangedException;
use App\Auth\Application\Exception\OAuthProtocolException;
use App\Auth\Application\Port\JwtGeneratorInterface;
use App\Auth\Application\ScopeAllowlist;
use App\Auth\Application\Service\IssuanceLockTimeout;
use App\Auth\Application\Service\TokenPairIssuer;
use App\Auth\Domain\Model\OAuth\AccessToken;
use App\Auth\Domain\Model\OAuth\Client;
use App\Auth\Domain\Model\OAuth\RefreshToken;
use App\Auth\Domain\Model\OAuth\SignInGrant;
use App\Auth\Domain\Model\OAuth\TokenMetadata;
use App\Auth\Domain\Model\User;
use App\Auth\Domain\Repository\OAuth\AccessTokenRepositoryInterface;
use App\Auth\Domain\Repository\OAuth\ClientRepositoryInterface;
use App\Auth\Domain\Repository\OAuth\RefreshTokenRepositoryInterface;
use App\Auth\Domain\Repository\OAuth\TokenMetadataRepositoryInterface;
use App\Auth\Domain\Repository\UserRepositoryInterface;
use App\Shared\Application\Port\TransactionPortInterface;
use App\Shared\Domain\Model\Email;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Throwable;

/**
 * Issuance writes the pair, its metadata and the signature inside one transaction, in
 * the order flush, metadata, sign, commit, with the lock waits bounded. The access token
 * records the grant that started its chain, which must fit the client.
 */
final class TokenPairIssuerTest extends TestCase
{
    private const string JKT = 'proof-key-thumbprint';

    /**
     * Every step in the order it ran, with the transaction boundaries.
     *
     * @var list<string>
     */
    private array $events = [];
    /** @var list<AccessToken> */
    private array $savedAccessTokens = [];
    private bool $clientActiveAtIssuance = true;
    /** @var list<TokenMetadata> */
    private array $savedMetadata = [];
    private bool $signingFails = false;
    private ?User $userUnderTheLock = null;
    private bool $userDeleted = false;
    private TokenPairIssuer $issuer;

    protected function setUp(): void
    {
        $accessTokens = $this->createStub(AccessTokenRepositoryInterface::class);
        $accessTokens->method('save')->willReturnCallback(function (AccessToken $token, bool $flush): void {
            $this->events[] = $flush ? 'access token saved and flushed' : 'access token saved';
            $this->savedAccessTokens[] = $token;
        });
        $refreshTokens = $this->createStub(RefreshTokenRepositoryInterface::class);
        $refreshTokens->method('save')->willReturnCallback(function (RefreshToken $token, bool $flush): void {
            $this->events[] = $flush ? 'refresh token saved and flushed' : 'refresh token saved';
        });
        $clients = $this->createStub(ClientRepositoryInterface::class);
        $clients->method('lockActiveClientForIssuance')->willReturnCallback(function (): bool {
            $this->events[] = 'client locked';

            return $this->clientActiveAtIssuance;
        });

        $connection = $this->createStub(Connection::class);
        $connection->method('executeStatement')->willReturnCallback(function (string $sql): int {
            $this->events[] = $sql;

            return 0;
        });
        $entityManager = $this->createStub(EntityManagerInterface::class);
        $entityManager->method('getConnection')->willReturn($connection);
        $entityManager->method('flush')->willReturnCallback(function (): void {
            $this->events[] = 'flushed';
        });

        $jwt = $this->createStub(JwtGeneratorInterface::class);
        $jwt->method('generate')->willReturnCallback(function (): string {
            if ($this->signingFails) {
                $this->events[] = 'signing failed';

                throw new RuntimeException('injected signing failure');
            }
            $this->events[] = 'signed';

            return 'header.payload.signature';
        });
        $metadata = $this->createStub(TokenMetadataRepositoryInterface::class);
        $metadata->method('save')->willReturnCallback(function (TokenMetadata $entry): void {
            $this->events[] = 'metadata saved';
            $this->savedMetadata[] = $entry;
        });

        $users = $this->createStub(UserRepositoryInterface::class);
        $users->method('lockAndFind')->willReturnCallback(function (): ?User {
            $this->events[] = 'user locked';

            return $this->userDeleted ? null : $this->userUnderTheLock ?? $this->user();
        });

        $transaction = $this->createStub(TransactionPortInterface::class);
        $transaction->method('run')->willReturnCallback(function (callable $operation): mixed {
            $this->events[] = 'begin';
            try {
                $result = $operation();
            } catch (Throwable $failure) {
                $this->events[] = 'rolled back';

                throw $failure;
            }
            $this->events[] = 'committed';

            return $result;
        });

        $this->issuer = new TokenPairIssuer(
            accessTokenRepository: $accessTokens,
            refreshTokenRepository: $refreshTokens,
            scopeAllowlist: new ScopeAllowlist(['profile']),
            entityManager: $entityManager,
            jwtGenerator: $jwt,
            tokenMetadataRepository: $metadata,
            clientRepository: $clients,
            transaction: $transaction,
            userRepository: $users,
            accessTokenTtl: 3600,
            refreshTokenTtl: 2592000,
            maxChainLifetime: 7776000,
        );
    }

    public function testTheMetadataAndTheSignatureAreWrittenInsideTheTransactionAfterTheFlush(): void
    {
        $response = $this->issuer->issue($this->client(), $this->user(), ['profile'], self::JKT, 0, SignInGrant::Password, persistWithTokens: function (): void {
            $this->events[] = 'grant consumed';
        });

        self::assertSame('header.payload.signature', $response->getAccessToken());
        self::assertSame([
            'begin',
            sprintf("SET LOCAL lock_timeout = '%dms'", IssuanceLockTimeout::MILLISECONDS),
            'client locked',
            'user locked',
            'grant consumed',
            'access token saved',
            'refresh token saved',
            'flushed',
            'metadata saved',
            'signed',
            'committed',
        ], $this->events);
    }

    public function testTheDeviceNameLandsInTheMetadata(): void
    {
        $this->issuer->issue($this->client(), $this->user(), ['profile'], self::JKT, 0, SignInGrant::Password, deviceName: 'Living room');

        self::assertCount(1, $this->savedMetadata);
        self::assertSame('Living room', $this->savedMetadata[0]->getDeviceName());
    }

    public function testASigningFailureRollsBackThePairAndItsMetadata(): void
    {
        $this->signingFails = true;

        try {
            $this->issuer->issue($this->client(), $this->user(), ['profile'], self::JKT, 0, SignInGrant::Password);
            self::fail('The signing failure must propagate.');
        } catch (RuntimeException $failure) {
            self::assertSame('injected signing failure', $failure->getMessage());
        }

        self::assertNotContains('committed', $this->events);
        self::assertSame(['metadata saved', 'signing failed', 'rolled back'], array_slice($this->events, -3), 'The metadata was written inside the transaction that rolled back.');
    }

    public function testAClientRevokedUnderTheLockIsRefusedBeforeAnythingIsWritten(): void
    {
        $this->clientActiveAtIssuance = false;

        try {
            $this->issuer->issue($this->client(), $this->user(), ['profile'], self::JKT, 0, SignInGrant::Password);
            self::fail('A revoked client cannot be issued to.');
        } catch (OAuthProtocolException $refusal) {
            self::assertSame('invalid_client', $refusal->error);
        }

        self::assertSame(['client locked', 'rolled back'], array_slice($this->events, -2));
        self::assertNotContains('access token saved', $this->events);
    }

    /** @return iterable<string, array{User}> */
    public static function accountsWhoseAccessEnded(): iterable
    {
        $disabled = User::register(new Email('disabled@baander.app'), 'hashed', 'Disabled');
        $disabled->disable();

        yield 'disabled account' => [$disabled];
        yield 'guest past its expiry' => [User::createGuest('Expired guest', new \DateTimeImmutable('-1 second'))];
    }

    /** A disable or a guest expiry that committed while the grant waited for the lock refuses it. */
    #[DataProvider('accountsWhoseAccessEnded')]
    public function testAnAccountWhoseAccessEndedUnderTheLockGetsNothing(User $locked): void
    {
        $this->userUnderTheLock = $locked;

        try {
            $this->issuer->issue($this->client(), $this->user(), [], self::JKT, 0, SignInGrant::Password, persistWithTokens: function (): void {
                $this->events[] = 'grant consumed';
            });
            self::fail('An account whose access ended gets no tokens.');
        } catch (AccountAccessEndedException) {
        }

        self::assertSame(['user locked', 'rolled back'], array_slice($this->events, -2));
        self::assertNotContains('grant consumed', $this->events);
        self::assertSame([], $this->savedAccessTokens);
    }

    /** @return iterable<string, array{bool, bool}> */
    public static function credentialsChangedUnderTheLock(): iterable
    {
        yield 'user deleted' => [true, false];
        yield 'epoch moved on an account whose access also ended' => [false, true];
    }

    #[DataProvider('credentialsChangedUnderTheLock')]
    public function testAGoneUserOrAMovedEpochIsRefusedAsAChangedCredential(bool $deleted, bool $accessEnded): void
    {
        $this->userDeleted = $deleted;
        if ($accessEnded) {
            $this->userUnderTheLock = User::createGuest('Expired guest', new \DateTimeImmutable('-1 second'));
        }

        $this->expectException(CredentialsChangedException::class);

        $this->issuer->issue($this->client(), $this->user(), [], self::JKT, $deleted ? 0 : 1, SignInGrant::Password);
    }

    public function testAGuestBeforeItsExpiryIsIssuedTo(): void
    {
        $this->userUnderTheLock = User::createGuest('Party guest', new \DateTimeImmutable('+1 day'));

        $response = $this->issuer->issue($this->client(), $this->user(), [], self::JKT, 0, SignInGrant::Password);

        self::assertSame('header.payload.signature', $response->getAccessToken());
        self::assertContains('committed', $this->events);
    }

    public function testATokenRequestedWithoutScopesCarriesNone(): void
    {
        $response = $this->issuer->issue($this->client(), $this->user(), [], self::JKT, 0, SignInGrant::Password);

        self::assertSame([], $response->getScopes());
    }

    /** @return iterable<string, array{Client, SignInGrant}> */
    public static function grantsThatFitTheirClient(): iterable
    {
        yield 'password sign-in of the first-party client' => [self::firstPartyClient(), SignInGrant::Password];
        yield 'passkey sign-in of the first-party client' => [self::firstPartyClient(), SignInGrant::Passkey];
        yield 'authorization code of a personal access client' => [Client::createPersonalAccess('Owner CLI'), SignInGrant::AuthorizationCode];
        yield 'device code of a TV' => [Client::registerDevice('Living room TV'), SignInGrant::DeviceCode];
    }

    #[DataProvider('grantsThatFitTheirClient')]
    public function testTheAccessTokenRecordsTheGrantThatStartedItsChain(Client $client, SignInGrant $grant): void
    {
        $this->issuer->issue($client, $this->user(), [], self::JKT, 0, $grant);

        self::assertCount(1, $this->savedAccessTokens);
        self::assertSame($grant, $this->savedAccessTokens[0]->getGrant());
    }

    /** @return iterable<string, array{Client, SignInGrant}> */
    public static function grantsForTheWrongClient(): iterable
    {
        yield 'password sign-in of a personal access client' => [Client::createPersonalAccess('Owner CLI'), SignInGrant::Password];
        yield 'passkey sign-in of a TV' => [Client::registerDevice('Living room TV'), SignInGrant::Passkey];
        yield 'authorization code of the first-party client' => [self::firstPartyClient(), SignInGrant::AuthorizationCode];
        yield 'device code of the first-party client' => [self::firstPartyClient(), SignInGrant::DeviceCode];
    }

    /**
     * Only the first-party client takes a password or passkey sign-in, and it takes nothing else,
     * so a grant handler that forgot to refuse a client cannot mint a pair with the wrong authority.
     */
    #[DataProvider('grantsForTheWrongClient')]
    public function testAGrantThatDoesNotFitTheClientIsRefusedBeforeAnythingIsWritten(Client $client, SignInGrant $grant): void
    {
        try {
            $this->issuer->issue($client, $this->user(), [], self::JKT, 0, $grant);
            self::fail('The grant does not fit the client.');
        } catch (OAuthProtocolException $refusal) {
            self::assertSame('unauthorized_client', $refusal->error);
        }

        self::assertSame([], $this->events, 'Nothing was locked or written.');
    }

    private function client(): Client
    {
        return self::firstPartyClient();
    }

    private static function firstPartyClient(): Client
    {
        return Client::create('Browser', ['https://baander.app/callback'], firstParty: true);
    }

    private function user(): User
    {
        return User::register(new Email('issuer@baander.app'), 'hashed', 'Issuer');
    }
}
