<?php

declare(strict_types=1);

namespace App\Transcode\Application\DTO;

use App\Shared\Domain\Model\Uuid;

/** A live transcode session started for a party, and the member playback it belongs to. */
final readonly class PartyTranscodePlayback
{
    /** @param ?Uuid $itemId the party item it was started for; null once that item was deleted */
    public function __construct(
        public Uuid $sessionId,
        public Uuid $userId,
        public string $requestId,
        public ?Uuid $itemId,
    ) {
    }

    /** The member playback the session belongs to: the automatic quality tiers of one start share it. */
    public function playback(): string
    {
        return $this->userId->toString() . ' ' . $this->requestId;
    }
}
