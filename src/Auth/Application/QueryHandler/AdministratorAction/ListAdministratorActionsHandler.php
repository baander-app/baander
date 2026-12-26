<?php

declare(strict_types=1);

namespace App\Auth\Application\QueryHandler\AdministratorAction;

use App\Auth\Application\DTO\AdministratorActionPage;
use App\Auth\Application\Port\AdministratorActionLogInterface;
use App\Auth\Application\Query\AdministratorAction\ListAdministratorActionsQuery;
use App\Shared\Application\Exception\InvalidInputException;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

final readonly class ListAdministratorActionsHandler
{
    public function __construct(
        private AdministratorActionLogInterface $log,
    ) {
    }

    /** @throws InvalidInputException when the page is out of range */
    #[AsMessageHandler]
    public function __invoke(ListAdministratorActionsQuery $query): AdministratorActionPage
    {
        if ($query->limit < 1 || $query->limit > ListAdministratorActionsQuery::MAX_LIMIT) {
            throw new InvalidInputException(sprintf('limit must be between 1 and %d.', ListAdministratorActionsQuery::MAX_LIMIT));
        }
        if ($query->offset < 0) {
            throw new InvalidInputException('offset must be 0 or more.');
        }

        return $this->log->page($query->limit, $query->offset);
    }
}
