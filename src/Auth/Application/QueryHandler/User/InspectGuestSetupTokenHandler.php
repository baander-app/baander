<?php

declare(strict_types=1);

namespace App\Auth\Application\QueryHandler\User;

use App\Auth\Application\DTO\GuestSetupInvitation;
use App\Auth\Application\Exception\GuestSetupRefusedException;
use App\Auth\Application\Query\User\InspectGuestSetupTokenQuery;
use App\Auth\Application\Service\GuestSetupLinks;
use DateTimeImmutable;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/** What the setup page shows for its link; a link preview or a second visit spends nothing. */
final readonly class InspectGuestSetupTokenHandler
{
    public function __construct(
        private GuestSetupLinks $links,
    ) {
    }

    /** @throws GuestSetupRefusedException when the link was used, expired, or is not valid */
    #[AsMessageHandler]
    public function __invoke(InspectGuestSetupTokenQuery $query): GuestSetupInvitation
    {
        return $this->links->invitation($query->token, new DateTimeImmutable());
    }
}
