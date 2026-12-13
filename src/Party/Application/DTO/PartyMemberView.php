<?php

declare(strict_types=1);

namespace App\Party\Application\DTO;

use App\Party\Domain\Model\PartyParticipant;
use App\Party\Domain\ValueObject\MemberRole;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;

final readonly class PartyMemberView
{
    /**
     * @param string $displayName the member's display name
     * @param ?Uuid  $viewer      the user the member is shown to; without one, no reader sees the member's following device
     */
    public function __construct(
        public PartyParticipant $model,
        public MemberRole $role,
        public PublicId $userId,
        public PublicId $sessionId,
        public string $displayName,
        public ?Uuid $viewer = null,
    ) {
    }

    /** The member as shown to the user. */
    public function seenBy(Uuid $viewer): self
    {
        return new self($this->model, $this->role, $this->userId, $this->sessionId, $this->displayName, $viewer);
    }

    /**
     * The playback client ID of the device that plays the party for the member, shown to the member
     * alone, so another of their devices knows it does not play; null for anyone else, and while no
     * device follows.
     */
    public function followDevice(): ?string
    {
        return $this->viewer?->equals($this->model->getUserId()) === true ? $this->model->getFollowDevice() : null;
    }
}
