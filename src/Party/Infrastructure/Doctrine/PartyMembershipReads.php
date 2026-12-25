<?php

declare(strict_types=1);

namespace App\Party\Infrastructure\Doctrine;

use App\Party\Application\DTO\PartyInvitationView;
use App\Party\Application\DTO\PartyJoinRequestView;
use App\Party\Application\DTO\PartyPendingInvitationView;
use App\Party\Application\Port\PartyMembershipReadPortInterface;
use App\Party\Domain\Model\PartyJoinRequest;
use App\Party\Domain\ValueObject\PartyKind;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Types\Types;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

#[AsAlias(PartyMembershipReadPortInterface::class)]
final readonly class PartyMembershipReads implements PartyMembershipReadPortInterface
{
    public function __construct(
        private Connection $connection,
    ) {
    }

    public function pendingRequests(Uuid $sessionId, DateTimeImmutable $at): array
    {
        /** @var list<array{public_id: string, name: string, created_at: string}> $rows */
        $rows = $this->connection->fetchAllAssociative(
            <<<'SQL'
                SELECT requester.public_id, requester.name, request.created_at
                FROM party_join_requests request
                JOIN users requester ON requester.id = request.user_id
                WHERE request.session_id = :session AND request.created_at > :since
                ORDER BY request.created_at, request.id
                SQL,
            [
                'session' => $sessionId->toString(),
                'since' => $at->modify(sprintf('-%d seconds', PartyJoinRequest::LAPSE_SECONDS)),
            ],
            ['since' => Types::DATETIME_IMMUTABLE],
        );

        return array_map(function (array $row): PartyJoinRequestView {
            $requestedAt = $this->instant($row['created_at']);

            return new PartyJoinRequestView(
                PublicId::fromString($row['public_id']),
                $row['name'],
                $requestedAt,
                $requestedAt->modify(sprintf('+%d seconds', PartyJoinRequest::LAPSE_SECONDS)),
            );
        }, $rows);
    }

    public function invitations(Uuid $sessionId): array
    {
        /** @var list<array{public_id: string, name: string, created_at: string, declined_at: ?string, in_party: bool}> $rows */
        $rows = $this->connection->fetchAllAssociative(
            <<<'SQL'
                SELECT invitee.public_id, invitee.name, invitation.created_at, invitation.declined_at,
                       EXISTS (
                           SELECT 1 FROM party_participants participant
                           WHERE participant.session_id = invitation.session_id
                             AND participant.user_id = invitation.user_id
                             AND participant.left_at IS NULL
                       ) AS in_party
                FROM party_invitations invitation
                JOIN users invitee ON invitee.id = invitation.user_id
                WHERE invitation.session_id = :session
                ORDER BY invitation.created_at, invitation.id
                SQL,
            ['session' => $sessionId->toString()],
        );

        return array_map(fn (array $row): PartyInvitationView => new PartyInvitationView(
            PublicId::fromString($row['public_id']),
            $row['name'],
            $this->instant($row['created_at']),
            $row['declined_at'] === null ? null : $this->instant($row['declined_at']),
            $row['in_party'],
        ), $rows);
    }

    public function pendingInvitations(Uuid $userId): array
    {
        /** @var list<array{public_id: string, kind: string, host_name: ?string, created_at: string}> $rows */
        $rows = $this->connection->fetchAllAssociative(
            <<<'SQL'
                SELECT party.public_id, party.kind, host.name AS host_name, invitation.created_at
                FROM party_invitations invitation
                JOIN party_sessions party ON party.id = invitation.session_id
                LEFT JOIN users host ON host.id = party.host_user_id
                WHERE invitation.user_id = :user
                  AND invitation.declined_at IS NULL
                  AND party.ended_at IS NULL
                  AND NOT EXISTS (
                      SELECT 1 FROM party_participants participant
                      WHERE participant.session_id = invitation.session_id
                        AND participant.user_id = invitation.user_id
                        AND participant.left_at IS NULL
                  )
                ORDER BY invitation.created_at DESC, invitation.id DESC
                SQL,
            ['user' => $userId->toString()],
        );

        return array_map(fn (array $row): PartyPendingInvitationView => new PartyPendingInvitationView(
            PublicId::fromString($row['public_id']),
            PartyKind::from($row['kind']),
            $row['host_name'],
            $this->instant($row['created_at']),
        ), $rows);
    }

    public function recentCompanions(Uuid $userId, int $limit): array
    {
        /** @var list<string> $ids */
        $ids = $this->connection->fetchFirstColumn(
            <<<'SQL'
                SELECT companion.user_id
                FROM party_participants mine
                JOIN party_participants companion
                  ON companion.session_id = mine.session_id AND companion.user_id <> mine.user_id
                WHERE mine.user_id = :user
                GROUP BY companion.user_id
                ORDER BY max(companion.joined_at) DESC, companion.user_id
                LIMIT :limit
                SQL,
            ['user' => $userId->toString(), 'limit' => $limit],
            ['limit' => ParameterType::INTEGER],
        );

        return array_map(Uuid::fromString(...), $ids);
    }

    private function instant(string $value): DateTimeImmutable
    {
        $instant = $this->connection->convertToPHPValue($value, Types::DATETIME_IMMUTABLE);

        return $instant instanceof DateTimeImmutable ? $instant : throw new \UnexpectedValueException('The database answered no instant.');
    }
}
