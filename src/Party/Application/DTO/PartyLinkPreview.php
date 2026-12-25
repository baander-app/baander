<?php

declare(strict_types=1);

namespace App\Party\Application\DTO;

use App\Party\Domain\ValueObject\BarSource;
use App\Party\Domain\ValueObject\InvitationStanding;
use App\Party\Domain\ValueObject\PartyKind;
use App\Shared\Domain\Model\PublicId;
use DateTimeImmutable;

/**
 * What a party's link shows a signed-in user: the host's name, the party's kind and where the
 * user stands with it. Nothing about what plays or who takes part.
 */
final readonly class PartyLinkPreview
{
    /**
     * @param ?BarSource         $barSource            who barred the user; set only while they are barred
     * @param bool               $recap                whether the user may read the ended party's recap
     * @param bool               $endedByAdministrator whether an administrator ended the party; true only once it has ended
     * @param ?DateTimeImmutable $requestLapsesAt      when the user's pending request lapses; set only while it is pending
     * @param ?InvitationStanding $invitation          whether an invited user declined; null for one the party's room remembers without an invitation, and for everyone who is not invited
     */
    public function __construct(
        public PublicId $sessionId,
        public PartyKind $kind,
        public ?string $hostName,
        public PartyViewerStatus $status,
        public ?BarSource $barSource = null,
        public bool $recap = false,
        public bool $endedByAdministrator = false,
        public ?DateTimeImmutable $requestLapsesAt = null,
        public ?InvitationStanding $invitation = null,
    ) {
    }
}
