<?php

declare(strict_types=1);

namespace App\Auth\Infrastructure\Security;

use App\Auth\Application\Http\AccessTokenAttributes;
use App\Auth\Application\Port\SignInSessionsInterface;
use App\Auth\Domain\Model\OAuth\ValueObject\ChainId;
use App\Shared\Domain\Model\Uuid;
use Doctrine\DBAL\Connection;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Reads sign-in sessions as scalar statements, so neither a managed entity nor a cached token
 * verdict answers.
 *
 * A chain is live while it holds a refresh token that a refresh could still redeem, the
 * predicate of RefreshTokenRepository::consumeByTokenId() plus the refresh's account fence: not
 * revoked, not consumed, not expired, the chain not past its absolute expiry, issued under the
 * user's current credential epoch, to a client that is not revoked, for an account whose
 * access has not ended. A rotation consumes the presented token and inserts its successor in
 * one transaction, so every snapshot holds one unconsumed token of a live chain.
 *
 * Times compare with clock_timestamp(), the wall clock; now() would be the enclosing
 * transaction's start. The guest term spells out the NULL case: a guest whose expiry is never
 * stores NULL, which a bare comparison would drop.
 */
#[AsAlias(SignInSessionsInterface::class)]
final readonly class DoctrineSignInSessions implements SignInSessionsInterface
{
    private const string LIVE_CHAIN = <<<'SQL'
        SELECT EXISTS (
            SELECT 1
              FROM oauth_refresh_tokens refresh_token
              JOIN oauth_access_tokens access_token ON access_token.id = refresh_token.access_token_id
              JOIN users account ON account.id = access_token.user_id
              JOIN oauth_clients client ON client.id = access_token.client_id
             WHERE refresh_token.chain_id = :chain_id
               AND access_token.user_id = :member
               AND NOT refresh_token.revoked
               AND refresh_token.used_at IS NULL
               AND (refresh_token.expires_at IS NULL OR refresh_token.expires_at > clock_timestamp())
               AND refresh_token.chain_expires_at > clock_timestamp()
               AND refresh_token.credential_epoch >= account.credential_epoch
               AND NOT client.revoked
               AND NOT account.disabled
               AND (NOT account.guest OR account.guest_expires_at IS NULL OR account.guest_expires_at > clock_timestamp())
        )::int
        SQL;

    public function __construct(
        private Connection $connection,
        private RequestStack $requestStack,
    ) {
    }

    public function currentChain(): ?string
    {
        $tokenId = $this->requestStack->getMainRequest()?->attributes->get(AccessTokenAttributes::TOKEN_ID)
            |> AccessTokenAttributes::tokenId(...);
        if ($tokenId === null) {
            return null;
        }

        $chainId = $this->connection->fetchOne(
            'SELECT chain_id FROM oauth_access_tokens WHERE token_id = :token_id',
            ['token_id' => $tokenId],
        );

        return is_string($chainId) ? $chainId : null;
    }

    public function isLive(string $chainId, Uuid $member): bool
    {
        try {
            $chain = ChainId::fromString($chainId);
        } catch (\InvalidArgumentException) {
            return false;
        }

        $live = $this->connection->fetchOne(self::LIVE_CHAIN, [
            'chain_id' => $chain->toString(),
            'member' => $member->toString(),
        ]);

        return (int) $live === 1;
    }
}
