<?php

declare(strict_types=1);

namespace App\Auth\Application\CommandHandler\OAuth;

use App\Auth\Application\Command\OAuth\RevokeSignedInDeviceCommand;
use App\Auth\Application\Service\TokenChainRevoker;
use App\Auth\Domain\Repository\OAuth\AccessTokenRepositoryInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Revokes a member's signed-in device through the chain revoker, so its tokens end and
 * its WebSocket connections close. Returns false when the chain is not the member's live
 * non-first-party chain, leaving it untouched.
 */
final readonly class RevokeSignedInDeviceHandler
{
    public function __construct(
        private AccessTokenRepositoryInterface $accessTokenRepository,
        private TokenChainRevoker $chainRevoker,
    ) {
    }

    #[AsMessageHandler]
    public function __invoke(RevokeSignedInDeviceCommand $command): bool
    {
        if ($this->accessTokenRepository->findLiveSignedInDevice($command->userId, $command->chainId) === null) {
            return false;
        }

        $this->chainRevoker->revoke($command->chainId);

        return true;
    }
}
