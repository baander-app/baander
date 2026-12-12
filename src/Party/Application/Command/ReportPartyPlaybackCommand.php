<?php

declare(strict_types=1);

namespace App\Party\Application\Command;

use App\Party\Domain\ValueObject\SyncHealth;
use App\Shared\Application\Exception\InvalidInputException;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;

/**
 * A member's player reports how it follows the party. A report from the member's following
 * device renews their lease; one about the current item can mark it loaded, end an item that has
 * no catalogue length, or hold the party while the player buffers.
 */
final readonly class ReportPartyPlaybackCommand
{
    /**
     * @param ?PublicId $itemId   the party item the player plays; null before it has one
     * @param ?float    $position the player's position in the item, in seconds
     * @param ?float    $drift    the player's distance from the party's position, in seconds; positive when ahead
     * @param bool      $loaded   the player has loaded the item and can start it
     * @param bool      $ended    the player reached the end of the item's media
     *
     * @throws InvalidInputException when the device, position or drift is malformed
     */
    public function __construct(
        public Uuid $sessionId,
        public Uuid $userId,
        public string $deviceId,
        public ?PublicId $itemId,
        public SyncHealth $health,
        public ?float $position = null,
        public ?float $drift = null,
        public bool $loaded = false,
        public bool $ended = false,
    ) {
        PartyInput::device($deviceId);
        PartyInput::position($position);
        PartyInput::drift($drift);
    }

    /**
     * A report from what a client sent.
     *
     * @throws InvalidInputException for an unknown sync health, an item ID that is no public ID, or what the constructor refuses
     */
    public static function fromInput(
        Uuid $sessionId,
        Uuid $userId,
        string $deviceId,
        ?string $itemId,
        string $health,
        ?float $position = null,
        ?float $drift = null,
        bool $loaded = false,
        bool $ended = false,
    ): self {
        return new self($sessionId, $userId, $deviceId, PartyInput::item($itemId), PartyInput::health($health), $position, $drift, $loaded, $ended);
    }
}
