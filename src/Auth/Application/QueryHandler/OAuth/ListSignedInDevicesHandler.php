<?php

declare(strict_types=1);

namespace App\Auth\Application\QueryHandler\OAuth;

use App\Auth\Application\Query\OAuth\ListSignedInDevicesQuery;
use App\Auth\Domain\Model\OAuth\SignedInDevice;
use App\Auth\Domain\Repository\OAuth\AccessTokenRepositoryInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

final readonly class ListSignedInDevicesHandler
{
    public function __construct(
        private AccessTokenRepositoryInterface $accessTokenRepository,
    ) {
    }

    /** @return list<SignedInDevice> */
    #[AsMessageHandler]
    public function __invoke(ListSignedInDevicesQuery $query): array
    {
        return $this->accessTokenRepository->findLiveSignedInDevices($query->userId);
    }
}
