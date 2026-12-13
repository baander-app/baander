<?php

declare(strict_types=1);

namespace App\Party\Infrastructure\Doctrine;

use App\Catalog\Application\Port\VideoPortInterface;
use App\Party\Application\DTO\PartyPlaybackCoverage;
use App\Party\Application\DTO\PartyPlaybackGrant;
use App\Party\Application\Exception\PartyRefusal;
use App\Party\Application\Exception\PartyRefusedException;
use App\Party\Application\Port\PartyPlaybackGrantPortInterface;
use App\Party\Application\Settings\PartySettingDefinitions;
use App\Shared\Application\Port\SystemSettingsPortInterface;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use Doctrine\DBAL\Connection;

/**
 * SQL over the party tables, one indexed statement per answer: playback asks on every segment a
 * member fetches without access of their own.
 */
final readonly class PartyPlaybackGrantLookup implements PartyPlaybackGrantPortInterface
{
    /**
     * The live, unbarred participation of :user in an active party, and an item of that party which
     * is its current item or waits in its queue, aliased s, p and i.
     */
    private const string GRANTED = <<<'SQL'
        FROM party_sessions s
        JOIN party_participants p ON p.session_id = s.id AND p.user_id = :user AND p.left_at IS NULL
        JOIN party_items i ON i.session_id = s.id
        WHERE s.ended_at IS NULL
          AND (i.id = s.current_item_id OR i.state = 'queued')
          AND NOT EXISTS (SELECT 1 FROM party_bars b WHERE b.user_id = :user AND b.session_id = s.id)
        SQL;

    public function __construct(
        private Connection $connection,
        private VideoPortInterface $videos,
        private SystemSettingsPortInterface $settings,
    ) {
    }

    public function grant(Uuid $userId, PublicId $partyId, Uuid $mediaId): ?PartyPlaybackGrant
    {
        $row = $this->connection->fetchAssociative(
            'SELECT s.id AS party_id, s.public_id AS party_public_id, i.id AS item_id '
            . self::GRANTED
            . ' AND s.public_id = :party AND (i.video_id = :media OR i.song_id = :media)'
            . ' ORDER BY (i.id = s.current_item_id) DESC, i.position LIMIT 1',
            ['user' => $userId->toString(), 'party' => $partyId->toString(), 'media' => $mediaId->toString()],
        );

        return $row === false ? null : self::granted($row + ['media_id' => $mediaId->toString()]);
    }

    public function regrant(Uuid $userId, Uuid $partyId, Uuid $itemId): ?PartyPlaybackGrant
    {
        $row = $this->connection->fetchAssociative(
            'SELECT s.id AS party_id, s.public_id AS party_public_id, i.id AS item_id, coalesce(i.video_id, i.song_id) AS media_id '
            . self::GRANTED
            . ' AND s.id = :party AND i.id = :item AND (i.video_id IS NOT NULL OR i.song_id IS NOT NULL)',
            ['user' => $userId->toString(), 'party' => $partyId->toString(), 'item' => $itemId->toString()],
        );

        return $row === false ? null : self::granted($row);
    }

    public function videoScope(PartyPlaybackGrant $grant): LibraryReadScope
    {
        return LibraryReadScope::restricted($this->videos->libraryIds($grant->mediaId));
    }

    public function coverage(Uuid $partyId): PartyPlaybackCoverage
    {
        $members = $this->connection->fetchFirstColumn(
            <<<'SQL'
                SELECT p.user_id FROM party_participants p
                JOIN party_sessions s ON s.id = p.session_id AND s.ended_at IS NULL
                WHERE p.session_id = :party AND p.left_at IS NULL
                  AND NOT EXISTS (SELECT 1 FROM party_bars b WHERE b.user_id = p.user_id AND b.session_id = p.session_id)
                SQL,
            ['party' => $partyId->toString()],
        );
        $items = $this->connection->fetchFirstColumn(
            <<<'SQL'
                SELECT i.id FROM party_items i
                JOIN party_sessions s ON s.id = i.session_id AND s.ended_at IS NULL
                WHERE i.session_id = :party AND (i.id = s.current_item_id OR i.state = 'queued')
                  AND (i.video_id IS NOT NULL OR i.song_id IS NOT NULL)
                SQL,
            ['party' => $partyId->toString()],
        );

        return new PartyPlaybackCoverage(
            array_map(strval(...), $members),
            array_map(strval(...), $items),
        );
    }

    public function assertSlotFree(int $playbacksHoldingSlots): void
    {
        if ($playbacksHoldingSlots >= (int) $this->settings->get(PartySettingDefinitions::MAX_TRANSCODE_SLOTS)) {
            throw new PartyRefusedException(PartyRefusal::NoStreamFree);
        }
    }

    /** @param array<string, mixed> $row */
    private static function granted(array $row): PartyPlaybackGrant
    {
        return new PartyPlaybackGrant(
            Uuid::fromString((string) $row['party_id']),
            PublicId::fromString((string) $row['party_public_id']),
            Uuid::fromString((string) $row['item_id']),
            Uuid::fromString((string) $row['media_id']),
        );
    }
}
