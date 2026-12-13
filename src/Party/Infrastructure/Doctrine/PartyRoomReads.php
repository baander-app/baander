<?php

declare(strict_types=1);

namespace App\Party\Infrastructure\Doctrine;

use App\Party\Application\DTO\PartyRoomMemberView;
use App\Party\Application\DTO\PartyRoomPastParty;
use App\Party\Application\DTO\PartyRoomView;
use App\Party\Application\Port\PartyRoomReadPortInterface;
use App\Party\Domain\ValueObject\LeaveReason;
use App\Party\Domain\ValueObject\PartyKind;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use DateTimeImmutable;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;

/**
 * Reads party rooms with the names and public IDs of the users they refer to, which live in Auth's
 * table, in one statement each. Plain selects take no row lock.
 */
final readonly class PartyRoomReads implements PartyRoomReadPortInterface
{
    private const string ROOMS = <<<'SQL'
        SELECT r.public_id, r.name, owner.public_id AS owner_public_id, owner.name AS owner_name, r.created_at, r.updated_at,
               (SELECT s.public_id FROM party_sessions s WHERE s.room_id = r.id AND s.ended_at IS NULL LIMIT 1) AS running_party_id
        FROM party_rooms r
        JOIN users owner ON owner.id = r.owner_user_id
        SQL;

    public function __construct(
        private Connection $connection,
    ) {
    }

    public function roomsOf(Uuid $ownerUserId): array
    {
        return $this->connection->fetchAllAssociative(
            self::ROOMS . ' WHERE r.owner_user_id = :owner ORDER BY r.created_at, r.id',
            ['owner' => $ownerUserId->toString()],
        ) |> $this->rooms(...);
    }

    public function all(): array
    {
        return $this->connection->fetchAllAssociative(self::ROOMS . ' ORDER BY r.created_at, r.id')
            |> $this->rooms(...);
    }

    public function room(Uuid $roomId): ?PartyRoomView
    {
        return $this->rooms($this->connection->fetchAllAssociative(self::ROOMS . ' WHERE r.id = :room', ['room' => $roomId->toString()]))[0] ?? null;
    }

    public function remembered(Uuid $roomId): array
    {
        /** @var list<array{public_id: string, name: string, remembered_at: string}> $rows */
        $rows = $this->connection->fetchAllAssociative(
            <<<'SQL'
                SELECT u.public_id, u.name, m.remembered_at
                FROM party_room_members m
                JOIN users u ON u.id = m.user_id
                WHERE m.room_id = :room
                ORDER BY m.remembered_at, u.public_id
                SQL,
            ['room' => $roomId->toString()],
        );

        return array_map(
            fn (array $row): PartyRoomMemberView => new PartyRoomMemberView(
                PublicId::fromString($row['public_id']),
                $row['name'],
                $this->instant($row['remembered_at']),
            ),
            $rows,
        );
    }

    public function pastParties(Uuid $roomId, Uuid $viewer): array
    {
        // The recap rule of PartyRecaps::isReadable() for a room's party: the viewer took part and
        // was not removed; the room keeps the recap past its 30 days.
        /** @var list<array{public_id: string, kind: string, created_at: string, ended_at: string, ended_by_administrator: bool}> $rows */
        $rows = $this->connection->fetchAllAssociative(
            <<<'SQL'
                SELECT s.public_id, s.kind, s.created_at, s.ended_at, s.ended_by_administrator
                FROM party_sessions s
                JOIN party_participants p ON p.session_id = s.id AND p.user_id = :viewer
                WHERE s.room_id = :room AND s.ended_at IS NOT NULL
                  AND (p.left_reason IS NULL OR p.left_reason NOT IN (:removed))
                ORDER BY s.ended_at DESC, s.id
                SQL,
            [
                'room' => $roomId->toString(),
                'viewer' => $viewer->toString(),
                'removed' => [LeaveReason::Removed->value, LeaveReason::RemovedByAdministrator->value],
            ],
            ['removed' => ArrayParameterType::STRING],
        );

        return array_map(
            fn (array $row): PartyRoomPastParty => new PartyRoomPastParty(
                PublicId::fromString($row['public_id']),
                PartyKind::from($row['kind']),
                $this->instant($row['created_at']),
                $this->instant($row['ended_at']),
                $row['ended_by_administrator'],
            ),
            $rows,
        );
    }

    /**
     * @param list<array<string, mixed>> $rows
     *
     * @return list<PartyRoomView>
     */
    private function rooms(array $rows): array
    {
        return array_map(
            fn (array $row): PartyRoomView => new PartyRoomView(
                publicId: PublicId::fromString((string) $row['public_id']),
                name: (string) $row['name'],
                ownerUserId: PublicId::fromString((string) $row['owner_public_id']),
                ownerName: (string) $row['owner_name'],
                runningPartyId: $row['running_party_id'] === null ? null : PublicId::fromString((string) $row['running_party_id']),
                createdAt: $this->instant($row['created_at']),
                updatedAt: $this->instant($row['updated_at']),
            ),
            $rows,
        );
    }

    private function instant(mixed $value): DateTimeImmutable
    {
        $instant = $this->connection->convertToPHPValue($value, Types::DATETIME_IMMUTABLE);

        return $instant instanceof DateTimeImmutable ? $instant : throw new \UnexpectedValueException('The database answered no instant.');
    }
}
