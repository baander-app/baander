<?php

declare(strict_types=1);

namespace App\Party\Domain\Model;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use DateTimeImmutable;
use InvalidArgumentException;

/**
 * A named room with a permanent link, in which its owner starts parties one after another. The
 * people it remembers, those who held an invitation to one of its parties, join its later parties
 * without one.
 *
 * Not the live room of a party's sockets, which LivePartyRoomsPortInterface and the party room
 * reconciler keep: that one lives and dies with one party, and this one outlasts its parties.
 */
final class PartyRoom
{
    public const int MAX_NAME_LENGTH = 100;

    private function __construct(
        private PartyRoomState $state,
    ) {
    }

    /** @throws InvalidArgumentException when the name is blank or longer than the limit */
    public static function open(Uuid $ownerUserId, string $name): self
    {
        $now = new DateTimeImmutable();

        return new self(new PartyRoomState(
            id: new Uuid(),
            publicId: new PublicId(),
            ownerUserId: $ownerUserId,
            name: self::validName($name),
            createdAt: $now,
            updatedAt: $now,
        ));
    }

    /**
     * Reconstitute a PartyRoom from persistence.
     *
     * This is intended for use by the repository layer only.
     */
    public static function reconstitute(PartyRoomState $state): self
    {
        return new self($state);
    }

    /** @throws InvalidArgumentException when the name is blank or longer than the limit */
    public function rename(string $name): void
    {
        $this->state->name = self::validName($name);
        $this->state->updatedAt = new DateTimeImmutable();
    }

    public function isOwnedBy(Uuid $userId): bool
    {
        return $this->state->ownerUserId->equals($userId);
    }

    public function getId(): Uuid
    {
        return $this->state->id;
    }

    public function getPublicId(): PublicId
    {
        return $this->state->publicId;
    }

    public function getOwnerUserId(): Uuid
    {
        return $this->state->ownerUserId;
    }

    public function getName(): string
    {
        return $this->state->name;
    }

    public function getCreatedAt(): DateTimeImmutable
    {
        return $this->state->createdAt;
    }

    public function getUpdatedAt(): DateTimeImmutable
    {
        return $this->state->updatedAt;
    }

    public function getState(): PartyRoomState
    {
        return $this->state;
    }

    /** The name without its surrounding whitespace, 1 to 100 characters. */
    private static function validName(string $name): string
    {
        $name = trim($name);
        $length = mb_strlen($name);

        return $length >= 1 && $length <= self::MAX_NAME_LENGTH
            ? $name
            : throw new InvalidArgumentException(sprintf('A room\'s name is 1 to %d characters.', self::MAX_NAME_LENGTH));
    }
}
