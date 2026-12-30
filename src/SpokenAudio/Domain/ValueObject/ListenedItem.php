<?php

declare(strict_types=1);

namespace App\SpokenAudio\Domain\ValueObject;

use App\Shared\Domain\Model\Uuid;

/** An audiobook or a podcast episode, in which a member can have a position. */
final readonly class ListenedItem
{
    private function __construct(public Uuid $id, public bool $isEpisode) {}

    public static function book(Uuid $id): self
    {
        return new self($id, false);
    }

    public static function episode(Uuid $id): self
    {
        return new self($id, true);
    }
}
