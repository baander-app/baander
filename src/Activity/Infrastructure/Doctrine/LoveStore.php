<?php

declare(strict_types=1);

namespace App\Activity\Infrastructure\Doctrine;

use App\Activity\Application\Port\LoveKind;
use App\Activity\Application\Port\LovePortInterface;
use App\Shared\Domain\Model\Uuid;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/** The love tables, one per kind, read and written in SQL for the reasons MemberItemTable gives. */
final readonly class LoveStore implements LovePortInterface
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private ClockInterface $clock,
    ) {
    }

    #[\Override]
    public function set(Uuid $member, LoveKind $kind, Uuid $item): void
    {
        $this->table($kind)->store($member, $item, ['loved_at' => $this->clock->now()], ['loved_at' => Types::DATETIME_IMMUTABLE], 'DO NOTHING');
    }

    #[\Override]
    public function unset(Uuid $member, LoveKind $kind, Uuid $item): void
    {
        $this->table($kind)->remove($member, $item);
    }

    #[\Override]
    public function lovedAt(Uuid $member, LoveKind $kind, array $items): array
    {
        return array_map(
            static fn (mixed $time): DateTimeImmutable => new DateTimeImmutable((string) $time),
            $this->table($kind)->values($member, $items, 'loved_at'),
        );
    }

    #[\Override]
    public function page(Uuid $member, LoveKind $kind, int $offset, int $limit): array
    {
        $table = $this->table($kind);

        return $this->connection()->fetchFirstColumn(
            "SELECT {$table->itemColumn} FROM {$table->name} WHERE user_id = :member ORDER BY loved_at DESC, {$table->itemColumn} DESC LIMIT :limit OFFSET :offset",
            ['member' => $member->toString(), 'limit' => $limit, 'offset' => $offset],
            ['limit' => ParameterType::INTEGER, 'offset' => ParameterType::INTEGER],
        ) |> self::uuids(...);
    }

    #[\Override]
    public function move(LoveKind $kind, Uuid $source, Uuid $target): void
    {
        $this->table($kind)->move($source, $target);
    }

    /**
     * @param list<Uuid> $items
     *
     * @return bool whether a member has one of them
     */
    public function lock(LoveKind $kind, array $items): bool
    {
        return $this->table($kind)->lock($items);
    }

    private function table(LoveKind $kind): MemberItemTable
    {
        return match ($kind) {
            LoveKind::Song => new MemberItemTable($this->connection(), 'song_loves', 'song_id'),
            LoveKind::Album => new MemberItemTable($this->connection(), 'album_loves', 'album_id'),
            LoveKind::Artist => new MemberItemTable($this->connection(), 'artist_loves', 'artist_id'),
            LoveKind::Movie => new MemberItemTable($this->connection(), 'movie_loves', 'movie_id'),
            LoveKind::Publication => new MemberItemTable($this->connection(), 'publication_loves', 'publication_id'),
            LoveKind::Book => new MemberItemTable($this->connection(), 'book_loves', 'book_id'),
        };
    }

    /**
     * @param list<mixed> $ids
     *
     * @return list<Uuid>
     */
    private static function uuids(array $ids): array
    {
        return array_map(static fn (mixed $id): Uuid => Uuid::fromString((string) $id), $ids);
    }

    private function connection(): Connection
    {
        return $this->entityManager->getConnection();
    }
}
