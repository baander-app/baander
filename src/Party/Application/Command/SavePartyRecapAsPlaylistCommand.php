<?php

declare(strict_types=1);

namespace App\Party\Application\Command;

use App\Playlist\Application\Port\PlaylistCreationPortInterface;
use App\Shared\Application\Exception\InvalidInputException;
use App\Shared\Domain\Model\Uuid;

/** Saves the songs of a jam's recap that the user sees on their own as a new private playlist of theirs. */
final readonly class SavePartyRecapAsPlaylistCommand
{
    public const int NAME_LENGTH = PlaylistCreationPortInterface::NAME_LENGTH;

    /**
     * @throws InvalidInputException when the playlist's name is blank or longer than a playlist name may be
     */
    public function __construct(
        public Uuid $sessionId,
        public Uuid $userId,
        public string $name,
    ) {
        if (trim($name) === '' || mb_strlen($name) > self::NAME_LENGTH) {
            throw new InvalidInputException(sprintf('A playlist\'s name has 1 to %d characters.', self::NAME_LENGTH));
        }
    }
}
