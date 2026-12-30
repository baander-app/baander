<?php

declare(strict_types=1);

namespace App\Auth\Application\QueryHandler\OAuth;

use App\Auth\Application\DTO\PendingDeviceAuthorizationDTO;
use App\Auth\Application\Query\OAuth\GetDeviceAuthorizationQuery;
use App\Auth\Application\Service\PendingDeviceCodeFinder;
use App\Auth\Application\TvDeviceClient;
use App\Auth\Domain\Model\OAuth\SignInGrant;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Shows the signed-in user which client a user code belongs to before they approve it.
 */
final readonly class GetDeviceAuthorizationHandler
{
    public function __construct(
        private PendingDeviceCodeFinder $pendingDeviceCodes,
    ) {
    }

    #[AsMessageHandler]
    public function __invoke(GetDeviceAuthorizationQuery $query): PendingDeviceAuthorizationDTO
    {
        $deviceCode = $this->pendingDeviceCodes->find($query->userCode);

        $clientId = $deviceCode->getClient()->getPublicId()->toString();

        return new PendingDeviceAuthorizationDTO(
            userCode: $deviceCode->getUserCode(),
            clientId: $clientId,
            clientName: $deviceCode->getClient()->getName(),
            scopes: $deviceCode->getScopeIdentifiers(),
            expiresAt: $deviceCode->getExpiresAt(),
            readsAllLibraries: TvDeviceClient::readsAllLibraries($clientId, SignInGrant::DeviceCode, $deviceCode->getScopeIdentifiers(), $query->administrator),
        );
    }
}
