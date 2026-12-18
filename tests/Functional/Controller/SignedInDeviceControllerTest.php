<?php

declare(strict_types=1);

namespace App\Tests\Functional\Controller;

use App\Auth\Application\Command\OAuth\ApproveDeviceCodeCommand;
use App\Auth\Application\Command\OAuth\ExchangeDeviceCodeCommand;
use App\Auth\Application\Command\OAuth\ExchangeRefreshTokenCommand;
use App\Auth\Application\Command\OAuth\IssueTokenCommand;
use App\Auth\Application\DTO\ClientCredentials;
use App\Auth\Application\DTO\TokenResponseDTO;
use App\Auth\Application\Exception\OAuthProtocolException;
use App\Auth\Domain\Model\OAuth\Client;
use App\Auth\Domain\Model\OAuth\SignInGrant;
use App\Auth\Domain\Model\OAuth\TokenId;
use App\Auth\Domain\Model\User;
use App\Auth\Domain\Repository\OAuth\ClientRepositoryInterface;
use App\Auth\Domain\Repository\OAuth\RefreshTokenRepositoryInterface;
use App\Tests\Functional\TestCase;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

/**
 * A member's signed-in TVs and apps: the live non-first-party chains listed under
 * /api/user/signed-in-devices and the revoke action that ends one through its chain.
 */
final class SignedInDeviceControllerTest extends TestCase
{
    private const string SIGNED_IN_URI = '/api/user/signed-in-devices';

    public function testADeviceGrantChainIsListedWithItsDeviceAndClientNamesAndSurvivesARefresh(): void
    {
        $user = $this->createTestUser();
        [$client, $tokens, $chainId] = $this->signInDevice($user, 'Living room TV', 'Living room');

        $listed = $this->listed($user);
        self::assertCount(1, $listed);
        self::assertSame([
            'chainId' => $chainId,
            'clientName' => 'Living room TV',
            'deviceName' => 'Living room',
            'lastUsedAt' => $listed[0]['lastUsedAt'],
        ], $listed[0]);
        self::assertIsString($listed[0]['lastUsedAt']);

        $refreshed = $this->refresh($client, (string) $tokens->getRefreshToken());
        self::assertNotNull($refreshed->getRefreshToken());

        $afterRefresh = $this->listed($user);
        self::assertCount(1, $afterRefresh, 'A refresh keeps the chain in one row.');
        self::assertSame($chainId, $afterRefresh[0]['chainId']);
        self::assertSame('Living room', $afterRefresh[0]['deviceName']);
        self::assertSame('Living room TV', $afterRefresh[0]['clientName']);
    }

    public function testAChainWithoutADeviceNameIsListedUnderItsClientName(): void
    {
        $user = $this->createTestUser();
        $this->signInDevice($user, 'Bedroom TV');

        $listed = $this->listed($user);

        self::assertCount(1, $listed);
        self::assertSame('Bedroom TV', $listed[0]['clientName']);
        self::assertSame('Bedroom TV', $listed[0]['deviceName']);
    }

    public function testFirstPartyWebSessionsAreNotListed(): void
    {
        $user = $this->createTestUser();
        $web = Client::create(
            'Baander web',
            ['https://baander.app/callback'],
            passwordClient: true,
            firstParty: true,
        );
        $this->service(ClientRepositoryInterface::class)->saveClient($web);
        $this->bus()->dispatch(new IssueTokenCommand(
            $web->getId(),
            $user->getId(),
            'web-proof-key',
            $user->getCredentialEpoch(),
            SignInGrant::Password,
        ));
        $this->signInDevice($user, 'Living room TV', 'Living room');

        $listed = $this->listed($user);

        self::assertCount(1, $listed);
        self::assertSame('Living room TV', $listed[0]['clientName']);
    }

    public function testAChainThatRevokesItsOwnTokenThroughTheRevokeEndpointLeavesTheListAndCannotRefresh(): void
    {
        $user = $this->createTestUser();
        [$client, $tokens] = $this->signInDevice($user, 'Living room TV', 'Living room');
        self::assertCount(1, $this->listed($user));

        $revoke = $this->delegatedRequest('POST', '/api/oauth/revoke', $user, ['library'], [
            'token' => $tokens->getRefreshToken(),
            'tokenTypeHint' => 'refresh_token',
        ]);

        self::assertSame(200, $revoke->getStatusCode(), (string) $revoke->getContent());
        self::assertSame([], $this->listed($user));
        self::assertSame('invalid_grant', $this->refreshError($client, (string) $tokens->getRefreshToken()));
    }

    public function testRevokingAListedChainEndsItAndItsNextRefreshFails(): void
    {
        $user = $this->createTestUser();
        [$client, $tokens, $chainId] = $this->signInDevice($user, 'Living room TV', 'Living room');

        $response = $this->authenticatedRequest('DELETE', self::SIGNED_IN_URI . '/' . $chainId, $user);
        $data = $this->assertJsonResponse($response, 200, 'data');
        self::assertSame('Signed-in device revoked.', $data['data']['message']);

        self::assertSame([], $this->listed($user));
        self::assertSame('invalid_grant', $this->refreshError($client, (string) $tokens->getRefreshToken()));
    }

    public function testAnotherMembersChainsAreNeverListedOrRevocable(): void
    {
        $owner = $this->createTestUser('owner-signed-in@baander.app');
        $other = $this->createTestUser('other-signed-in@baander.app');
        [, , $ownerChain] = $this->signInDevice($owner, 'Owner TV', 'Living room');
        [$otherClient, $otherTokens, $otherChain] = $this->signInDevice($other, 'Other TV', 'Kitchen');

        self::assertSame([$ownerChain], array_column($this->listed($owner), 'chainId'));
        self::assertSame([$otherChain], array_column($this->listed($other), 'chainId'));

        $refusal = $this->authenticatedRequest('DELETE', self::SIGNED_IN_URI . '/' . $otherChain, $owner);

        self::assertSame(404, $refusal->getStatusCode(), (string) $refusal->getContent());
        self::assertSame([$ownerChain], array_column($this->listed($owner), 'chainId'));
        self::assertSame([$otherChain], array_column($this->listed($other), 'chainId'));
        self::assertNotNull($this->refresh($otherClient, (string) $otherTokens->getRefreshToken())->getRefreshToken());
    }

    public function testAnEndedOrExpiredChainIsNotListed(): void
    {
        $user = $this->createTestUser();
        [, , $chainId] = $this->signInDevice($user, 'Living room TV', 'Living room');
        self::assertCount(1, $this->listed($user));

        $connection = $this->entityManager->getConnection();
        $connection->executeStatement("UPDATE oauth_access_tokens SET expires_at = NOW() - INTERVAL '1 minute' WHERE chain_id = ?", [$chainId]);
        $connection->executeStatement("UPDATE oauth_refresh_tokens SET expires_at = NOW() - INTERVAL '1 minute' WHERE chain_id = ?", [$chainId]);

        self::assertSame([], $this->listed($user));
    }

    public function testTheRouteRequiresFirstPartyAuthentication(): void
    {
        $user = $this->createTestUser();
        $this->signInDevice($user, 'Living room TV', 'Living room');

        self::assertSame(401, $this->anonymousRequest('GET', self::SIGNED_IN_URI)->getStatusCode());
        self::assertSame(401, $this->anonymousRequest('DELETE', self::SIGNED_IN_URI . '/' . $this->listedChainOfOther($user))->getStatusCode());
        self::assertSame(403, $this->delegatedRequest('GET', self::SIGNED_IN_URI, $user, ['library'])->getStatusCode());
    }

    public function testAnInvalidChainIdAnswers400(): void
    {
        $user = $this->createTestUser();

        $response = $this->authenticatedRequest('DELETE', self::SIGNED_IN_URI . '/not-a-chain-id', $user);

        self::assertSame(400, $response->getStatusCode(), (string) $response->getContent());
    }

    /** @return array{Client, TokenResponseDTO, string} */
    private function signInDevice(User $user, string $clientName, ?string $deviceName = null): array
    {
        $client = Client::create($clientName, [], deviceClient: true);
        $this->service(ClientRepositoryInterface::class)->saveClient($client);
        $body = [
            'client_id' => $client->getPublicId()->toString(),
            'scope' => 'library',
        ];
        if ($deviceName !== null) {
            $body['device_name'] = $deviceName;
        }

        $authorization = $this->anonymousRequest('POST', '/api/oauth/device/authorize', $body);
        $codes = $this->assertJsonResponse($authorization, 200);
        self::assertIsString($codes['user_code']);
        self::assertIsString($codes['device_code']);

        $this->bus()->dispatch(new ApproveDeviceCodeCommand(
            userCode: $codes['user_code'],
            userId: $user->getId(),
            credentialEpoch: $user->getCredentialEpoch(),
        ));
        $tokens = $this->bus()->dispatch(new ExchangeDeviceCodeCommand(
            credentials: new ClientCredentials($client->getPublicId()->toString()),
            deviceCode: $codes['device_code'],
            dpopJkt: 'device-proof-key',
            ipAddress: '198.51.100.7',
            userAgent: 'BaanderTV/1.0',
            clientFingerprint: 'device-fingerprint',
        ))->last(HandledStamp::class)?->getResult();
        self::assertInstanceOf(TokenResponseDTO::class, $tokens);
        $refreshToken = $this->service(RefreshTokenRepositoryInterface::class)
            ->findByTokenId(TokenId::fromString((string) $tokens->getRefreshToken()));
        self::assertNotNull($refreshToken);
        $chainId = $refreshToken->getChainId();
        self::assertNotNull($chainId);

        return [$client, $tokens, $chainId->toString()];
    }

    /** @return list<array{chainId: string, clientName: string, deviceName: string, lastUsedAt: ?string}> */
    private function listed(User $user): array
    {
        $data = $this->assertJsonResponse(
            $this->authenticatedRequest('GET', self::SIGNED_IN_URI, $user),
            200,
            'data',
        );
        self::assertIsArray($data['data']);

        return array_values($data['data']);
    }

    private function listedChainOfOther(User $user): string
    {
        $listed = $this->listed($user);
        self::assertNotEmpty($listed);

        return $listed[0]['chainId'];
    }

    private function refresh(Client $client, string $refreshToken): TokenResponseDTO
    {
        $tokens = $this->bus()->dispatch(new ExchangeRefreshTokenCommand(
            credentials: new ClientCredentials($client->getPublicId()->toString()),
            refreshToken: $refreshToken,
            dpopJkt: 'device-proof-key',
            clientFingerprint: 'device-fingerprint',
        ))->last(HandledStamp::class)?->getResult();
        self::assertInstanceOf(TokenResponseDTO::class, $tokens);

        return $tokens;
    }

    private function refreshError(Client $client, string $refreshToken): string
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
