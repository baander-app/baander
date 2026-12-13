<?php

declare(strict_types=1);

namespace App\Party\Infrastructure\Doctrine;

use App\Party\Application\DTO\PartyOverview;
use App\Party\Application\DTO\PartyOverviewMember;
use App\Party\Application\DTO\PartyQueueItemView;
use App\Party\Application\Port\PartyClockPortInterface;
use App\Party\Application\Port\PartyOverviewPortInterface;
use App\Party\Domain\ValueObject\ItemState;
use App\Party\Domain\ValueObject\LeaveReason;
use App\Party\Domain\ValueObject\MediaKind;
use App\Party\Domain\ValueObject\MemberRole;
use App\Party\Domain\ValueObject\MemberState;
use App\Party\Domain\ValueObject\PartyKind;
use App\Party\Domain\ValueObject\PlaybackState;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Transcode\Application\Port\PartyTranscodeSlotUsagePortInterface;
use DateTimeImmutable;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;

/**
 * Reads parties for oversight in three statements whatever their number: the parties with their
 * hosts and rooms, their current items and their members. Plain selects take no row lock, so a read
 * neither waits for a party's turn nor changes what its members see. Transcode then counts each
 * party's slots in a read of its own per party, as it counts them against the party's limit.
 */
final readonly class PartyOverviewReads implements PartyOverviewPortInterface
{
    private const string PARTIES = <<<'SQL'
        SELECT s.id, s.public_id, s.kind, s.max_members, s.play_state, s.created_at, s.ended_at,
               s.ended_by_administrator, host.public_id AS host_public_id, host.name AS host_name,
               room.public_id AS room_public_id, room.name AS room_name
        FROM party_sessions s
        LEFT JOIN users host ON host.id = s.host_user_id
        LEFT JOIN party_rooms room ON room.id = s.room_id
        SQL;

    public function __construct(
        private Connection $connection,
        private PartyClockPortInterface $clock,
        private PartyTranscodeSlotUsagePortInterface $slots,
    ) {
    }

    public function running(): array
    {
        return $this->connection->fetchAllAssociative(self::PARTIES . ' WHERE s.ended_at IS NULL ORDER BY s.created_at, s.id')
            |> $this->overviews(...);
    }

    public function find(PublicId $publicId): ?PartyOverview
    {
        $parties = $this->connection->fetchAllAssociative(self::PARTIES . ' WHERE s.public_id = :party', ['party' => $publicId->toString()]);

        return $this->overviews($parties)[0] ?? null;
    }

    /**
     * @param list<array<string, mixed>> $parties
     *
     * @return list<PartyOverview>
     */
    private function overviews(array $parties): array
    {
        if ($parties === []) {
            return [];
        }

        $observedAt = $this->clock->now();
        $ids = array_map(static fn (array $party): string => (string) $party['id'], $parties);
        $items = $this->currentItems($ids);
        $members = $this->members($ids);

        return array_map(
            fn (array $party): PartyOverview => new PartyOverview(
                publicId: PublicId::fromString((string) $party['public_id']),
                kind: PartyKind::from((string) $party['kind']),
                hostUserId: $party['host_public_id'] === null ? null : PublicId::fromString((string) $party['host_public_id']),
                hostName: $party['host_name'] === null ? null : (string) $party['host_name'],
                currentItem: $items[(string) $party['id']] ?? null,
                playbackState: PlaybackState::from((string) $party['play_state']),
                members: $members[(string) $party['id']] ?? [],
                maxMembers: (int) $party['max_members'],
                startedAt: $this->instant($party['created_at']),
                endedAt: $party['ended_at'] === null ? null : $this->instant($party['ended_at']),
                endedByAdministrator: $this->connection->convertToPHPValue($party['ended_by_administrator'], Types::BOOLEAN) === true,
                observedAt: $observedAt,
                transcodeSlotsInUse: $this->slots->slotsInUse(Uuid::fromString((string) $party['id'])),
                roomId: $party['room_public_id'] === null ? null : PublicId::fromString((string) $party['room_public_id']),
                roomName: $party['room_name'] === null ? null : (string) $party['room_name'],
            ),
            $parties,
        );
    }

    /**
     * @param list<string> $ids
     *
     * @return array<string, PartyQueueItemView> by party ID, for the parties that stand on an item
     */
    private function currentItems(array $ids): array
    {
        /** @var list<array{session_id: string, public_id: string, media_kind: string, state: string, title: string, subtitle: ?string, added_by_name: ?string, media_public_id: ?string, added_by_public_id: ?string}> $rows */
        $rows = $this->connection->fetchAllAssociative(
            <<<'SQL'
                SELECT s.id AS session_id, item.public_id, item.media_kind, item.state, item.title, item.subtitle,
                       item.added_by_name, coalesce(video.public_id, song.public_id) AS media_public_id,
                       adder.public_id AS added_by_public_id
                FROM party_sessions s
                JOIN party_items item ON item.id = s.current_item_id
                LEFT JOIN videos video ON video.id = item.video_id
                LEFT JOIN songs song ON song.id = item.song_id
                LEFT JOIN users adder ON adder.id = item.added_by
                WHERE s.id IN (:parties)
                SQL,
            ['parties' => $ids],
            ['parties' => ArrayParameterType::STRING],
        );

        $items = [];
        foreach ($rows as $row) {
            $items[$row['session_id']] = new PartyQueueItemView(
                PublicId::fromString($row['public_id']),
                MediaKind::from($row['media_kind']),
                $row['media_public_id'] === null ? null : PublicId::fromString($row['media_public_id']),
                ItemState::from($row['state']),
                $row['title'],
                $row['subtitle'],
                $row['added_by_public_id'] === null ? null : PublicId::fromString($row['added_by_public_id']),
                $row['added_by_name'],
            );
        }

        return $items;
    }

    /**
     * The members as PartyParticipant::isMember() counts them: live, or taken out by the party's end.
     *
     * @param list<string> $ids
     *
     * @return array<string, list<PartyOverviewMember>> by party ID, in joining order
     */
    private function members(array $ids): array
    {
        /** @var list<array{session_id: string, public_id: string, name: string, member_state: string, joined_at: string, role: string}> $rows */
        $rows = $this->connection->fetchAllAssociative(
            <<<'SQL'
                SELECT p.session_id, u.public_id, u.name, p.member_state, p.joined_at,
                       CASE WHEN p.user_id = s.host_user_id THEN 'host' ELSE 'member' END AS role
                FROM party_participants p
                JOIN party_sessions s ON s.id = p.session_id
                JOIN users u ON u.id = p.user_id
                WHERE p.session_id IN (:parties) AND (p.left_at IS NULL OR p.left_reason = :ended)
                ORDER BY p.joined_at, p.id
                SQL,
            ['parties' => $ids, 'ended' => LeaveReason::PartyEnded->value],
            ['parties' => ArrayParameterType::STRING],
        );

        $members = [];
        foreach ($rows as $row) {
            $members[$row['session_id']][] = new PartyOverviewMember(
                PublicId::fromString($row['public_id']),
                $row['name'],
                MemberRole::from($row['role']),
                MemberState::from($row['member_state']),
                $this->instant($row['joined_at']),
            );
        }

        return $members;
    }

    private function instant(mixed $value): DateTimeImmutable
    {
        $instant = $this->connection->convertToPHPValue($value, Types::DATETIME_IMMUTABLE);

        return $instant instanceof DateTimeImmutable ? $instant : throw new \UnexpectedValueException('The database answered no instant.');
    }
}
