<?php

declare(strict_types=1);

namespace App\Party\Application\DTO;

use App\Shared\Application\Exception\InvalidInputException;
use App\Shared\Domain\Model\PublicId;
use InvalidArgumentException;

/** A video, episode, song or album a member names by its public ID. */
final readonly class PartyMediaReference
{
    /** @param ?PublicId $videoId for an episode, the file to play; null plays its first available file */
    public function __construct(
        public PartyMediaType $type,
        public PublicId $id,
        public ?PublicId $videoId = null,
    ) {
    }

    /**
     * A reference from what a client sent.
     *
     * @throws InvalidInputException for an unknown type, an ID that is no public ID, or a video named for anything but an episode
     */
    public static function fromInput(string $type, string $id, ?string $videoId = null): self
    {
        $kind = PartyMediaType::tryFrom($type) ?? throw new InvalidInputException(sprintf('"%s" is no media type a party plays.', $type));
        if ($videoId !== null && $kind !== PartyMediaType::Episode) {
            throw new InvalidInputException('Only an episode names the video to play.');
        }

        try {
            return new self($kind, PublicId::fromString($id), $videoId === null ? null : PublicId::fromString($videoId));
        } catch (InvalidArgumentException) {
            throw new InvalidInputException('A media ID is a public ID.');
        }
    }
}
