<?php

declare(strict_types=1);

namespace App\Party\Infrastructure;

use App\Party\Application\DTO\PartyInvitationView;
use App\Party\Application\DTO\PartyItemView;
use App\Party\Application\DTO\PartyMemberView;
use App\Party\Application\DTO\PartyQueueItemView;
use App\Party\Application\DTO\PartySessionView;
use App\Party\Application\Port\PartyPublicIdentityPortInterface;
use App\Party\Application\Port\PartyMediaDurationPortInterface;
use App\Party\Domain\Model\PartyInvitation;
use App\Party\Domain\Model\PartyParticipant;
use App\Party\Domain\Model\SyncedPartySession;
use App\Party\Domain\ValueObject\ItemState;
use App\Party\Domain\ValueObject\MediaKind;
use App\Shared\Application\Exception\NotFoundException;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use Doctrine\DBAL\ArrayParameterType;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;

final readonly class PartyPublicIdentity implements PartyPublicIdentityPortInterface
{
    public function __construct(
        private Connection $connection,
        private PartyMediaDurationPortInterface $durations,
    ) {
    }

    public function session(SyncedPartySession $session, DateTimeImmutable $observedAt, ?array $participants = null, ?Uuid $viewer = null): PartySessionView
    {
        $hostUserId = $session->getHostUserId();
        $host = $hostUserId === null ? null : $this->publicId('users', $hostUserId);
        $item = $this->currentItem($session);
        [$roomId, $roomName] = $this->room($session);

        return new PartySessionView(
            $session,
            $host,
            $item?->mediaKind === MediaKind::Video ? $item->mediaId : null,
            $observedAt,
            $item,
            $participants === null ? null : $this->members($participants, $session, $viewer),
            $participants === null ? null : $this->queue($session),
            $roomId,
            $roomName,
        );
    }

    public function member(PartyParticipant $participant, SyncedPartySession $session, ?Uuid $viewer = null): PartyMemberView
    {
        return $this->members([$participant], $session, $viewer)[0];
    }

    public function members(array $participants, SyncedPartySession $session, ?Uuid $viewer = null): array
    {
        $users = $this->users(array_map(
            static fn (PartyParticipant $participant): Uuid => $participant->getUserId(),
            $participants,
        ));

        return array_map(
            static function (PartyParticipant $participant) use ($users, $session, $viewer): PartyMemberView {
                [$publicId, $name] = $users[$participant->getUserId()->toString()] ?? throw new NotFoundException('Party user not found.');

                return new PartyMemberView(
                    $participant,
                    $session->roleOf($participant->getUserId()),
                    $publicId,
                    $session->getPublicId(),
                    $name,
                    $viewer,
                );
            },
            $participants,
        );
    }

    public function invitations(array $invitations): array
    {
        $users = $this->users(array_map(
            static fn (PartyInvitation $invitation): Uuid => $invitation->getUserId(),
            $invitations,
        ));

        return array_map(
            static fn (PartyInvitation $invitation): PartyInvitationView => new PartyInvitationView(
                $invitation,
                ($users[$invitation->getUserId()->toString()] ?? throw new NotFoundException('Party user not found.'))[0],
            ),
            $invitations,
        );
    }

    public function userId(PublicId $publicId): Uuid
    {
        return $this->internalId('users', $publicId) ?? throw new NotFoundException('User not found.');
    }

    public function userPublicId(Uuid $id): PublicId
    {
        return $this->publicId('users', $id) ?? throw new NotFoundException('Party user not found.');
    }

    public function userName(Uuid $id): ?string
    {
        $name = $this->connection->fetchOne('SELECT name FROM users WHERE id = :id', ['id' => $id->toString()]);

        return is_string($name) ? $name : null;
    }

    public function recapItems(SyncedPartySession $session): array
    {
        return array_filter($this->queue($session), static fn (PartyQueueItemView $item): bool => $item->state !== ItemState::Queued)
            |> array_values(...);
    }

    /**
     * Every item of the party's queue in queue order, read in one statement.
     *
     * @return list<PartyQueueItemView>
     */
    private function queue(SyncedPartySession $session): array
    {
        /** @var list<array{public_id: string, media_kind: string, state: string, title: string, subtitle: ?string, added_by_name: ?string, media_public_id: ?string, added_by_public_id: ?string}> $rows */
        $rows = $this->connection->fetchAllAssociative(
            <<<'SQL'
                SELECT item.public_id, item.media_kind, item.state, item.title, item.subtitle, item.added_by_name,
                       coalesce(video.public_id, song.public_id) AS media_public_id,
                       adder.public_id AS added_by_public_id
                FROM party_items item
                LEFT JOIN videos video ON video.id = item.video_id
                LEFT JOIN songs song ON song.id = item.song_id
                LEFT JOIN users adder ON adder.id = item.added_by
                WHERE item.session_id = :session
                ORDER BY item.position, item.id
                SQL,
            ['session' => $session->getId()->toString()],
        );

        return array_map(
            static fn (array $row): PartyQueueItemView => new PartyQueueItemView(
                PublicId::fromString($row['public_id']),
                MediaKind::from($row['media_kind']),
                $row['media_public_id'] === null ? null : PublicId::fromString($row['media_public_id']),
                ItemState::from($row['state']),
                $row['title'],
                $row['subtitle'],
                $row['added_by_public_id'] === null ? null : PublicId::fromString($row['added_by_public_id']),
                $row['added_by_name'],
            ),
            $rows,
        );
    }

    /** The item the party's timeline stands on, with its media's public ID and catalogue length. */
    private function currentItem(SyncedPartySession $session): ?PartyItemView
    {
        $itemId = $session->getCurrentItemId();
        if ($itemId === null) {
            return null;
        }

        /** @var array{public_id: string, media_kind: string, state: string, media_id: ?string, media_public_id: ?string}|false $row */
        $row = $this->connection->fetchAssociative(
            <<<'SQL'
                SELECT item.public_id, item.media_kind, item.state,
                       coalesce(item.video_id, item.song_id) AS media_id,
                       coalesce(video.public_id, song.public_id) AS media_public_id
                FROM party_items item
                LEFT JOIN videos video ON video.id = item.video_id
                LEFT JOIN songs song ON song.id = item.song_id
                WHERE item.id = :item
                SQL,
            ['item' => $itemId->toString()],
        );
        if ($row === false) {
            return null;
        }

        $kind = MediaKind::from($row['media_kind']);

        return new PartyItemView(
            PublicId::fromString($row['public_id']),
            $kind,
            $row['media_public_id'] === null ? null : PublicId::fromString($row['media_public_id']),
            ItemState::from($row['state']),
            $row['media_id'] === null ? null : $this->durations->duration($kind, Uuid::fromString($row['media_id'])),
        );
    }

    /**
     * The public ID and current name of the party room the party runs in; nulls without a room,
     * and for a room deleted since the party was loaded.
     *
     * @return array{?PublicId, ?string}
     */
    private function room(SyncedPartySession $session): array
    {
        $roomId = $session->getRoomId();
        if ($roomId === null) {
            return [null, null];
        }

        /** @var array{public_id: string, name: string}|false $row */
        $row = $this->connection->fetchAssociative('SELECT public_id, name FROM party_rooms WHERE id = :id', ['id' => $roomId->toString()]);

        return $row === false ? [null, null] : [PublicId::fromString($row['public_id']), $row['name']];
    }

    /** @param 'users'|'videos' $table */
    private function publicId(string $table, Uuid $id): ?PublicId
    {
        $value = $this->connection->fetchOne('SELECT public_id FROM ' . $table . ' WHERE id = :id', ['id' => $id->toString()]);

        return is_string($value) ? PublicId::fromString($value) : null;
    }

    /**
     * The public IDs and display names of the users with the given IDs, read in one statement.
     *
     * @param list<Uuid> $ids
     *
     * @return array<string, array{PublicId, string}> by internal ID; an ID without a user has no entry
     */
    private function users(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        /** @var array<string, array{public_id: string, name: string}> $rows */
        $rows = $this->connection->fetchAllAssociativeIndexed(
            'SELECT id, public_id, name FROM users WHERE id IN (:ids)',
            ['ids' => array_map(static fn (Uuid $id): string => $id->toString(), $ids)],
            ['ids' => ArrayParameterType::STRING],
        );

        return array_map(
            static fn (array $row): array => [PublicId::fromString($row['public_id']), $row['name']],
            $rows,
        );
    }

    /** @param 'users'|'videos' $table */
    private function internalId(string $table, PublicId $publicId): ?Uuid
    {
        $value = $this->connection->fetchOne('SELECT id FROM ' . $table . ' WHERE public_id = :publicId', ['publicId' => $publicId->toString()]);

        return is_string($value) ? Uuid::fromString($value) : null;
    }
}
