<?php

declare(strict_types=1);

namespace App\Party\Application\Service;

use App\Auth\Application\DTO\DirectoryPerson;
use App\Auth\Application\Port\PeopleDirectoryInterface;
use App\Party\Application\DTO\PartyPersonView;
use App\Party\Application\Exception\PartyRefusal;
use App\Party\Application\Exception\PartyRefusedException;
use App\Party\Application\Port\PartyMembershipReadPortInterface;
use App\Shared\Domain\Model\Uuid;

/**
 * Finds people a host may invite, by display name: enabled accounts that have not expired,
 * guests included, never by email address and never the caller. People the caller took part in
 * parties with come first, the most recent first. Only a user who may host searches, since only a
 * host invites.
 */
final readonly class PartyPeopleSearch
{
    /** The shortest fragment searched; a shorter one finds nobody. */
    public const int MINIMUM_LENGTH = 2;
    public const int LIMIT = 10;
    /** How many recent companions rank before everyone else. */
    private const int COMPANIONS = 50;

    public function __construct(
        private PeopleDirectoryInterface $directory,
        private PartyMembershipReadPortInterface $reads,
        private HostingEligibility $hosting,
    ) {
    }

    /**
     * @return list<PartyPersonView>
     *
     * @throws PartyRefusedException when the caller may not host
     */
    public function search(Uuid $caller, string $query): array
    {
        if (!$this->hosting->mayHost($caller)) {
            throw new PartyRefusedException(PartyRefusal::MayNotHost);
        }

        $fragment = trim($query);
        if (mb_strlen($fragment) < self::MINIMUM_LENGTH) {
            return [];
        }

        $people = $this->directory->findByName(
            $fragment,
            self::LIMIT,
            $this->reads->recentCompanions($caller, self::COMPANIONS),
            excluding: $caller,
        );

        return array_map(
            static fn (DirectoryPerson $person): PartyPersonView => new PartyPersonView($person->publicId, $person->displayName),
            $people,
        );
    }
}
