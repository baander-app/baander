<?php

declare(strict_types=1);

namespace App\Party\Application\Command;

use App\Party\Application\DTO\PartyMediaReference;
use App\Party\Domain\ValueObject\PartyKind;
use App\Shared\Application\Exception\InvalidInputException;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;

/**
 * Starts a party of the kind from an item, or from the host's current playback: the item they
 * play, where they are in it, and the queue after it; in the host's party room when it names one.
 */
final readonly class CreatePartySessionCommand
{
    /**
     * @param PartyMediaReference       $item     the first item; an album starts with its first song and queues the rest
     * @param list<PartyMediaReference> $queue    from current playback, what follows the item
     * @param ?float                    $position from current playback, the seconds into the item it plays from;
     *                                            null starts the item in its ready check
     * @param ?PublicId                 $roomId   the host's party room the party starts in
     *
     * @throws InvalidInputException when an item is of a kind the party does not play, or the position is no position
     */
    public function __construct(
        public Uuid $hostUserId,
        public PartyKind $kind,
        public PartyMediaReference $item,
        public array $queue = [],
        public ?float $position = null,
        public int $maxMembers = 10,
        public ?PublicId $roomId = null,
    ) {
        PartyInput::position($position);
        foreach ([$item, ...$queue] as $reference) {
            PartyInput::requireKind($kind, $reference);
        }
    }

    /** Whether the party starts from the host's current playback, playing at once. */
    public function startsPlaying(): bool
    {
        return $this->position !== null;
    }
}
