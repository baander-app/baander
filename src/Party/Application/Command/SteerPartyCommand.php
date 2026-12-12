<?php

declare(strict_types=1);

namespace App\Party\Application\Command;

use App\Party\Domain\ValueObject\PartyAction;
use App\Shared\Application\Exception\InvalidInputException;
use App\Shared\Domain\Model\Uuid;

/**
 * A member's command to the party timeline. The request ID makes it idempotent: sent again,
 * it answers with the revision it produced and changes nothing.
 */
final readonly class SteerPartyCommand
{
    /**
     * @param ?float $position the seek target, or where play starts; seconds from the item's start
     * @param ?bool  $enabled  the new value of the setting the action changes
     *
     * @throws InvalidInputException when the action lacks what it needs or the position is no position
     */
    public function __construct(
        public Uuid $sessionId,
        public Uuid $userId,
        public Uuid $requestId,
        public PartyAction $action,
        public ?float $position = null,
        public ?bool $enabled = null,
    ) {
        PartyInput::position($position);
        if ($action === PartyAction::Seek && $position === null) {
            throw new InvalidInputException('A seek needs a position.');
        }
        if (($action === PartyAction::SetSharedControl || $action === PartyAction::SetWaitForEveryone) && $enabled === null) {
            throw new InvalidInputException('Changing a setting needs "enabled".');
        }
    }

    /**
     * A command from what a client sent.
     *
     * @throws InvalidInputException for a request ID that is no UUID, an unknown action, or what the constructor refuses
     */
    public static function fromInput(Uuid $sessionId, Uuid $userId, string $requestId, string $action, ?float $position = null, ?bool $enabled = null): self
    {
        return new self($sessionId, $userId, PartyInput::requestId($requestId), PartyInput::action($action), $position, $enabled);
    }

    /** @throws InvalidInputException for a request ID that is no UUID */
    public static function stepOut(Uuid $sessionId, Uuid $userId, string $requestId): self
    {
        return new self($sessionId, $userId, PartyInput::requestId($requestId), PartyAction::StepOut);
    }

    /** @throws InvalidInputException for a request ID that is no UUID */
    public static function returnToParty(Uuid $sessionId, Uuid $userId, string $requestId): self
    {
        return new self($sessionId, $userId, PartyInput::requestId($requestId), PartyAction::Return);
    }

    /** Whether the command steers the party's playback, rather than the sender's own place in it. */
    public function steersPlayback(): bool
    {
        return $this->action->isControl();
    }
}
