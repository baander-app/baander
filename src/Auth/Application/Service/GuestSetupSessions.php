<?php

declare(strict_types=1);

namespace App\Auth\Application\Service;

use App\Auth\Application\DTO\GuestSetupRefusal;
use App\Auth\Application\DTO\TokenResponseDTO;
use App\Auth\Application\Exception\AccountAccessEndedException;
use App\Auth\Application\Exception\CredentialsChangedException;
use App\Auth\Application\Exception\GuestSetupRefusedException;
use App\Auth\Domain\Model\OAuth\SignInGrant;
use App\Auth\Domain\Model\User;
use App\Auth\Domain\Repository\OAuth\ClientRepositoryInterface;
use App\Shared\Domain\Model\PublicId;
use DateTimeImmutable;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Starts the first session of a guest whose setup link was checked, in the transaction that
 * spends the link and stores the first credential.
 *
 * TokenPairIssuer locks the user row and compares its credential epoch with the one read when
 * the link was checked, then runs the write: it spends the link in one UPDATE and stores the
 * credential. A redemption that lost the race to another redemption finds the link spent, one
 * that lost it to a new link finds the epoch moved; either way it rolls back and is refused
 * with the link's state as of the winner's commit. A guest whose access ended while the
 * redemption waited for the lock (a disable, or its expiry) is refused as an invalid link,
 * which stays unspent.
 */
final readonly class GuestSetupSessions
{
    public function __construct(
        private GuestSetupLinks $links,
        private ClientRepositoryInterface $clients,
        private TokenPairIssuer $tokenPairIssuer,
        #[Autowire(param: 'auth.spa_client_id')]
        private string $spaClientId,
    ) {
    }

    /**
     * @param \Closure(): void $storeCredential writes the guest's first credential under the row lock
     *
     * @throws GuestSetupRefusedException when another redemption or a new link came first, or the guest's access ended
     */
    public function start(
        User $guest,
        string $token,
        DateTimeImmutable $checkedAt,
        SignInGrant $grant,
        string $dpopJkt,
        \Closure $storeCredential,
        ?string $ipAddress,
        ?string $userAgent,
        ?string $clientFingerprint,
    ): TokenResponseDTO {
        $client = $this->clients->findClientByPublicId(new PublicId($this->spaClientId));
        if ($client === null || $client->isRevoked()) {
            throw new \LogicException('The first-party client is not configured.');
        }

        try {
            return $this->tokenPairIssuer->issue(
                client: $client,
                user: $guest,
                requestedScopes: [],
                dpopJkt: $dpopJkt,
                credentialEpoch: $guest->getCredentialEpoch(),
                grant: $grant,
                clientFingerprint: $clientFingerprint,
                userAgent: $userAgent,
                ipAddress: $ipAddress,
                persistWithTokens: function () use ($guest, $token, $checkedAt, $storeCredential): void {
                    $this->links->spend($guest, $token, $checkedAt);
                    $storeCredential();
                },
            );
        } catch (CredentialsChangedException) {
            throw $this->links->refusal($token, $checkedAt);
        } catch (AccountAccessEndedException) {
            throw GuestSetupRefusedException::because(GuestSetupRefusal::Invalid);
        }
    }
}
