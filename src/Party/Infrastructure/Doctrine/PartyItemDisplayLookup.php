<?php

declare(strict_types=1);

namespace App\Party\Infrastructure\Doctrine;

use App\Catalog\Application\Port\PlayableMediaReadInterface;
use App\Media\Application\Port\ImagePortInterface;
use App\Media\Application\Port\StoragePortInterface;
use App\Media\Domain\Model\Image;
use App\Party\Application\DTO\PartyArtworkFile;
use App\Party\Application\DTO\PartyItemDisplay;
use App\Party\Application\Port\PartyItemDisplayPortInterface;
use App\Party\Domain\ValueObject\ItemState;
use App\Party\Domain\ValueObject\MediaKind;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use Doctrine\DBAL\Connection;

/**
 * Reads the snapshot an item took when it was added. A song's artwork is its album's cover, and a
 * video's imported artwork is an image of the media store; both are served by the party, since the
 * image routes show an image only to readers of its library. A provider's poster or still is
 * public and stays a URL.
 */
final readonly class PartyItemDisplayLookup implements PartyItemDisplayPortInterface
{
    private const string IMAGE_URL = '~^/api/images/(' . PublicId::PATTERN . ')/file$~D';

    public function __construct(
        private Connection $connection,
        private PlayableMediaReadInterface $catalog,
        private ImagePortInterface $images,
        private StoragePortInterface $storage,
    ) {
    }

    public function item(Uuid $sessionId, PublicId $itemId): ?PartyItemDisplay
    {
        /** @var array{public_id: string, media_kind: string, state: string, current: bool, title: string, subtitle: ?string, artwork: ?string}|false $row */
        $row = $this->connection->fetchAssociative(
            <<<'SQL'
                SELECT i.public_id, i.media_kind, i.state, (i.id = s.current_item_id) IS TRUE AS current, i.title, i.subtitle, i.artwork
                FROM party_items i
                JOIN party_sessions s ON s.id = i.session_id
                WHERE i.session_id = :session AND i.public_id = :item
                SQL,
            ['session' => $sessionId->toString(), 'item' => $itemId->toString()],
        );
        if ($row === false) {
            return null;
        }
        $kind = MediaKind::from($row['media_kind']);
        $served = $row['artwork'] !== null && ($kind === MediaKind::Song || preg_match(self::IMAGE_URL, $row['artwork']) === 1);

        return new PartyItemDisplay(
            PublicId::fromString($row['public_id']),
            $kind,
            ItemState::from($row['state']),
            (bool) $row['current'],
            $row['title'],
            $row['subtitle'],
            $served,
            $served ? null : $row['artwork'],
        );
    }

    public function artwork(Uuid $sessionId, PublicId $itemId): ?PartyArtworkFile
    {
        /** @var array{media_kind: string, artwork: ?string}|false $row */
        $row = $this->connection->fetchAssociative(
            'SELECT media_kind, artwork FROM party_items WHERE session_id = :session AND public_id = :item',
            ['session' => $sessionId->toString(), 'item' => $itemId->toString()],
        );
        $image = $row === false || $row['artwork'] === null ? null : $this->image(MediaKind::from($row['media_kind']), $row['artwork']);
        $path = $image === null ? null : $this->storage->resolve($image->getPath());

        return $path === null || !is_file($path) ? null : new PartyArtworkFile($path, $image->getMimeType());
    }

    private function image(MediaKind $kind, string $artwork): ?Image
    {
        if ($kind === MediaKind::Song) {
            $cover = preg_match(PublicId::REGEX, $artwork) === 1 ? $this->catalog->albumCoverImageId(PublicId::fromString($artwork)) : null;

            return $cover === null ? null : $this->images->findByUuid($cover);
        }

        return preg_match(self::IMAGE_URL, $artwork, $match) === 1 ? $this->images->findByPublicId(PublicId::fromString($match[1])) : null;
    }
}
