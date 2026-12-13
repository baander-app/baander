<?php

declare(strict_types=1);

namespace App\Party\Application\Service;

use App\Party\Application\DTO\PartyOverview;
use App\Party\Application\Port\PartyOverviewPortInterface;
use App\Party\Application\Port\PartySessionPortInterface;
use App\Shared\Application\Exception\NotFoundException;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;

/**
 * The server's parties as a super admin, or the console with its full authority, oversees them,
 * and the party an administrator's end or removal names. The admin API and the app:party:*
 * commands read through here, so both answer an unknown party alike.
 */
final readonly class PartyOversight
{
    public function __construct(
        private PartyOverviewPortInterface $overviews,
        private PartySessionPortInterface $sessions,
    ) {
    }

    /** @return list<PartyOverview> every party that has not ended, the oldest first */
    public function runningParties(): array
    {
        return $this->overviews->running();
    }

    /**
     * The party, running or ended.
     *
     * @throws NotFoundException when no party has the public ID
     */
    public function party(PublicId $publicId): PartyOverview
    {
        return $this->overviews->find($publicId) ?? throw new NotFoundException('Party not found.');
    }

    /**
     * The party's internal ID, which the commands that end a party and remove its members take.
     *
     * @throws NotFoundException when no party has the public ID
     */
    public function partyId(PublicId $publicId): Uuid
    {
        return $this->sessions->findByPublicId($publicId)?->getId() ?? throw new NotFoundException('Party not found.');
    }
}
