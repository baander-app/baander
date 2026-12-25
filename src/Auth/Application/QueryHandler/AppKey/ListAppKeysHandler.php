<?php

declare(strict_types=1);

namespace App\Auth\Application\QueryHandler\AppKey;

use App\Auth\Application\Query\AppKey\ListAppKeysQuery;
use App\Auth\Domain\Model\AppKey;
use App\Auth\Domain\Repository\AppKeyRepositoryInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

final readonly class ListAppKeysHandler
{
    public function __construct(private AppKeyRepositoryInterface $keys)
    {
    }

    /** @return list<AppKey> */
    #[AsMessageHandler]
    public function __invoke(ListAppKeysQuery $query): array
    {
        return $this->keys->forUser($query->userId);
    }
}
