<?php

declare(strict_types=1);

namespace App\Auth\Application\Service;

use App\Auth\Application\DTO\TokenResponseDTO;
use App\Auth\Application\Exception\AccountAccessEndedException;
use App\Auth\Application\Exception\CredentialsChangedException;
use App\Auth\Application\Exception\OAuthProtocolException;
use App\Auth\Application\Port\JwtGeneratorInterface;
use App\Auth\Application\ScopeAllowlist;
use App\Auth\Domain\Model\OAuth\AccessToken;
use App\Auth\Domain\Model\OAuth\Client;
use App\Auth\Domain\Model\OAuth\ClientType;
use App\Auth\Domain\Model\OAuth\RefreshToken;
use App\Auth\Domain\Model\OAuth\SignInGrant;
use App\Auth\Domain\Model\OAuth\TokenMetadata;
use App\Auth\Domain\Model\OAuth\ValueObject\ChainId;
use App\Auth\Domain\Model\OAuth\ValueObject\Scope;
use App\Auth\Domain\Model\User;
use App\Auth\Domain\Repository\OAuth\AccessTokenRepositoryInterface;
use App\Auth\Domain\Repository\OAuth\ClientRepositoryInterface;
use App\Auth\Domain\Repository\OAuth\RefreshTokenRepositoryInterface;
use App\Auth\Domain\Repository\OAuth\TokenMetadataRepositoryInterface;
use App\Auth\Domain\Repository\UserRepositoryInterface;
use App\Shared\Application\Port\TransactionPortInterface;
use DateInterval;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Mints the DPoP-bound token pair that starts a new refresh rotation chain.
 *
 * Password login, passkey login, the authorization code grant and the device
 * code grant all issue through here, so every user token carries the same
 * binding: the access token's `cnf.jkt` and the stored proof key that refresh
 * requires (RFC 9449), the client fingerprint when the token request sent
 * X-Baander-Client-Fingerprint and the device name when the requesting token
 * carried one. Refresh rotates the pair in RefreshTokenHandler and carries those
 * bindings forward.
 *
 * The access token records the sign-in grant that started the chain, which every
 * rotation copies. A password or passkey sign-in issues to the first-party client
 * only, and the first-party client receives nothing else; any other pairing is
 * refused before anything is locked or written.
 *
 * The client's row stays locked against revocation while the tokens are
 * written, so a client revoked concurrently either rejects the issuance or has
 * the new tokens revoked with the rest (ClientRepositoryInterface::lockActiveClientForIssuance).
 *
 * The user's row is locked next and the user read under that lock (lockAndFind()).
 * The credential epoch captured where the credential was proved (the login's user
 * read, or the code's approving token) must equal that copy's epoch; a deleted user
 * is refused the same way. A password change bumps the epoch first in its own
 * transaction, so issuance either finishes before the change, whose revocation then
 * catches the new tokens, or waits for it and refuses. Then the copy's access must
 * not have ended (User::isAccessEndedAt(), on a clock read under the lock): a disable
 * or a guest expiry that committed while the grant waited refuses it, though the
 * grant's own access check passed before the lock. Both tokens carry the captured
 * epoch, and the chain gets its absolute expiry from `auth.refresh.max_chain_lifetime`.
 *
 * The pair, its metadata and the signature are one transaction, in the order
 * flush, metadata, sign, commit, as the refresh rotation is: a signing failure
 * leaves no committed pair without its binding. The transaction runs through the
 * transaction port, whose failure cleanup discards the rolled-back entities and
 * releases a manager a flush failure closed, and its lock waits are bounded
 * (IssuanceLockTimeout).
 */
final class TokenPairIssuer
{
    private readonly DateInterval $accessTokenTtl;
    private readonly DateInterval $refreshTokenTtl;
    private readonly DateInterval $maxChainLifetime;

    public function __construct(
        private readonly AccessTokenRepositoryInterface $accessTokenRepository,
        private readonly RefreshTokenRepositoryInterface $refreshTokenRepository,
        private readonly ScopeAllowlist $scopeAllowlist,
        private readonly EntityManagerInterface $entityManager,
        private readonly JwtGeneratorInterface $jwtGenerator,
        private readonly TokenMetadataRepositoryInterface $tokenMetadataRepository,
        private readonly ClientRepositoryInterface $clientRepository,
        private readonly TransactionPortInterface $transaction,
        private readonly UserRepositoryInterface $userRepository,
        int $accessTokenTtl,
        int $refreshTokenTtl,
        #[Autowire(param: 'auth.refresh.max_chain_lifetime')]
        int $maxChainLifetime,
    ) {
        $this->accessTokenTtl = new DateInterval(sprintf('PT%dS', $accessTokenTtl));
        $this->refreshTokenTtl = new DateInterval(sprintf('PT%dS', $refreshTokenTtl));
        $this->maxChainLifetime = new DateInterval(sprintf('PT%dS', $maxChainLifetime));
    }

    /**
     * @param string[] $requestedScopes Filtered against the allowlist; none requested yields a token without scopes
     * @param int $credentialEpoch The user's credential epoch captured where the credential was proved
     * @param SignInGrant $grant How the credential was proved; it must fit the client
     * @param (callable(ChainId): void)|null $persistWithTokens Further writes that commit or roll back with the tokens;
     *                                                     it receives the chain the pair starts
     *
     * @throws OAuthProtocolException unauthorized_client when the grant does not fit the client, invalid_client
     *                                when the client was revoked before the tokens were stored
     * @throws CredentialsChangedException when the user's credential epoch moved past $credentialEpoch, or the user is gone
     * @throws AccountAccessEndedException when the user's access had ended by the time its row was locked
     */
    public function issue(
        Client $client,
        User $user,
        array $requestedScopes,
        string $dpopJkt,
        int $credentialEpoch,
        SignInGrant $grant,
        ?string $tokenName = null,
        ?string $clientFingerprint = null,
        ?string $deviceName = null,
        ?string $userAgent = null,
        ?string $ipAddress = null,
        ?callable $persistWithTokens = null,
    ): TokenResponseDTO {
        self::assertGrantFitsClient($grant, $client);
        $chainId = ChainId::generate();

        // Persist the proof key with the token so refresh can require the same key.
        $accessToken = AccessToken::issue(
            $client,
            $grant,
            $user,
            $this->resolveScopes($requestedScopes),
            $tokenName,
            $this->accessTokenTtl,
            $chainId,
            $dpopJkt,
            $credentialEpoch,
        );

        $refreshToken = RefreshToken::issue(
            $accessToken,
            $chainId,
            $this->refreshTokenTtl,
            maxChainLifetime: $this->maxChainLifetime,
        );

        return $this->transaction->run(function () use ($client, $user, $credentialEpoch, $chainId, $accessToken, $refreshToken, $persistWithTokens, $dpopJkt, $clientFingerprint, $deviceName, $userAgent, $ipAddress): TokenResponseDTO {
            IssuanceLockTimeout::apply($this->entityManager);
            if (!$this->clientRepository->lockActiveClientForIssuance($client->getId())) {
                throw OAuthProtocolException::invalidClient('The client has been revoked.');
            }
            $locked = $this->userRepository->lockAndFind($user->getId());
            if ($locked === null || $locked->getCredentialEpoch() !== $credentialEpoch) {
                throw new CredentialsChangedException();
            }
            if ($locked->isAccessEndedAt(new \DateTimeImmutable())) {
                throw new AccountAccessEndedException();
            }
            if ($persistWithTokens !== null) {
                $persistWithTokens($chainId);
            }
            $this->accessTokenRepository->save($accessToken, false);
            $this->refreshTokenRepository->save($refreshToken, false);
            $this->entityManager->flush();

            $this->tokenMetadataRepository->save(TokenMetadata::create(
                tokenId: $accessToken->getId(),
                userAgent: $userAgent,
                deviceName: $deviceName === '' ? null : $deviceName,
                clientFingerprint: $clientFingerprint === '' ? null : $clientFingerprint,
                ipAddress: $ipAddress,
            ));

            return new TokenResponseDTO(
                accessToken: $this->jwtGenerator->generate($accessToken, $dpopJkt),
                expiresIn: $this->accessTokenTtl->s,
                refreshToken: $refreshToken->getTokenId()->toString(),
                scopes: $accessToken->getScopeIdentifiers(),
            );
        });
    }

    /**
     * Password and passkey sign-ins issue to the first-party client alone, and it receives
     * tokens from nothing else, so a grant handler that forgot to refuse a client cannot mint a
     * pair whose authority does not match how the account approved it.
     *
     * @throws OAuthProtocolException unauthorized_client
     */
    private static function assertGrantFitsClient(SignInGrant $grant, Client $client): void
    {
        $firstPartyClient = $client->getType() === ClientType::FirstParty;
        if ($grant->isFirstPartySignIn() === $firstPartyClient) {
            return;
        }

        throw OAuthProtocolException::unauthorizedClient(
            $firstPartyClient
                ? 'The first-party client receives tokens from a password or passkey sign-in only.'
                : 'Only the first-party client receives tokens from a password or passkey sign-in.',
        );
    }

    /**
     * Requested scopes outside the allowlist are dropped.
     *
     * @param string[] $requestedScopes
     * @return Scope[]
     */
    private function resolveScopes(array $requestedScopes): array
    {
        return array_map(
            static fn (string $scope): Scope => new Scope($scope),
            array_values(array_unique($this->scopeAllowlist->filter($requestedScopes))),
        );
    }
}
