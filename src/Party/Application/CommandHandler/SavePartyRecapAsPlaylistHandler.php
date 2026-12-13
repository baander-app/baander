<?php

declare(strict_types=1);

namespace App\Party\Application\CommandHandler;

use App\Party\Application\Command\SavePartyRecapAsPlaylistCommand;
use App\Party\Application\DTO\PartyRecapPlaylist;
use App\Party\Application\Exception\PartyNotFoundException;
use App\Party\Application\Port\PartyClockPortInterface;
use App\Party\Application\Port\PartySessionPortInterface;
use App\Party\Application\Service\PartyRecaps;
use App\Party\Domain\Model\PartyItem;
use App\Party\Domain\Repository\PartyItemRepositoryInterface;
use App\Party\Domain\ValueObject\PartyKind;
use App\Playlist\Application\Port\PlaylistCreationPortInterface;
use App\Shared\Application\Exception\InvalidInputException;
use App\Shared\Domain\Model\Uuid;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Saves a jam's recap as a playlist of the saver's. The playlist takes the songs the saver sees
 * through their own library membership, each once, in the order the jam reached them; the rest of
 * the recap's items are reported unavailable, songs another member brought from a library the
 * saver cannot see among them.
 */
final readonly class SavePartyRecapAsPlaylistHandler
{
    public function __construct(
        private PartySessionPortInterface $sessions,
        private PartyItemRepositoryInterface $items,
        private PartyRecaps $recaps,
        private PartyClockPortInterface $clock,
        private PlaylistCreationPortInterface $playlists,
    ) {
    }

    /**
     * @throws PartyNotFoundException when the party is gone or the user does not read its recap
     * @throws InvalidInputException  when the party is a watch party, whose videos a playlist does not hold
     */
    #[AsMessageHandler]
    public function __invoke(SavePartyRecapAsPlaylistCommand $command): PartyRecapPlaylist
    {
        $session = $this->sessions->findByUuid($command->sessionId);
        if ($session === null || !$this->recaps->mayRead($session, $command->userId, $this->clock->now())) {
            throw new PartyNotFoundException();
        }
        if ($session->getKind() !== PartyKind::Jam) {
            throw new InvalidInputException('Only a jam\'s recap saves as a playlist.');
        }

        $items = array_filter($this->items->findBySession($session->getId()), static fn (PartyItem $item): bool => !$item->isQueued())
            |> array_values(...);
        $playlist = $this->playlists->createWithSongs($command->userId, $command->name, self::songIds($items));
        $held = array_flip(array_map(static fn (Uuid $songId): string => $songId->toString(), $playlist->songIds));

        $saved = [];
        $unavailable = [];
        foreach ($items as $item) {
            $songId = $item->getMediaId();
            if ($songId !== null && isset($held[$songId->toString()])) {
                $saved[] = $item->getPublicId();
            } else {
                $unavailable[] = $item->getPublicId();
            }
        }

        return new PartyRecapPlaylist($playlist->publicId, $saved, $unavailable);
    }

    /**
     * @param list<PartyItem> $items
     *
     * @return list<Uuid> the songs of the items whose media still exists, in item order
     */
    private static function songIds(array $items): array
    {
        return array_map(static fn (PartyItem $item): ?Uuid => $item->getMediaId(), $items)
            |> array_filter(...)
            |> array_values(...);
    }
}
