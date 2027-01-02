<?php

declare(strict_types=1);

namespace App\Activity\Infrastructure\Doctrine;

use App\Activity\Application\Port\RatingKind;
use App\Activity\Application\Port\RatingPortInterface;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/** The rating tables, one per kind, read and written in SQL for the reasons MemberItemTable gives. */
final readonly class RatingStore implements RatingPortInterface
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private ClockInterface $clock,
    ) {
    }

    #[\Override]
    public function set(Uuid $member, RatingKind $kind, Uuid $item, int $rating): void
    {
        $this->table($kind)->store(
            $member,
            $item,
            ['rating' => $rating, 'rated_at' => $this->clock->now()],
            ['rating' => Types::SMALLINT, 'rated_at' => Types::DATETIME_IMMUTABLE],
            'DO UPDATE SET rating = excluded.rating, rated_at = excluded.rated_at',
        );
    }

    #[\Override]
    public function unset(Uuid $member, RatingKind $kind, Uuid $item): void
    {
        $this->table($kind)->remove($member, $item);
    }

    #[\Override]
    public function ratings(Uuid $member, RatingKind $kind, array $items): array
    {
        /** @var array<string, int<1, 5>> */
        return $this->table($kind)->values($member, $items, 'rating');
    }

    #[\Override]
    public function bestAlbums(Uuid $member, LibraryReadScope $scope, int $offset, int $limit): array
    {
        $readable = $scope->isUnrestricted()
            ? ''
            : 'JOIN albums album ON album.id = rated.album_id AND album.library_id IN (:libraries)';
        /** @var list<string> $ids */
        $ids = $this->connection()->fetchFirstColumn(
            <<<SQL
                SELECT rated.album_id
                FROM album_ratings rated
                {$readable}
                WHERE rated.user_id = :member
                ORDER BY rated.rating DESC, rated.rated_at DESC, rated.album_id DESC
                LIMIT :limit OFFSET :offset
                SQL,
            [
                'member' => $member->toString(),
                'limit' => $limit,
                'offset' => $offset,
                ...($scope->isUnrestricted() ? [] : ['libraries' => $scope->getLibraryIds()]),
            ],
            ['limit' => ParameterType::INTEGER, 'offset' => ParameterType::INTEGER, 'libraries' => ArrayParameterType::STRING],
        );

        return array_map(Uuid::fromString(...), $ids);
    }

    /** Points the ratings of $source at $target; a member who rated both keeps the rating of $target and its time. */
    public function move(RatingKind $kind, Uuid $source, Uuid $target): void
    {
        $this->table($kind)->move($source, $target);
    }

    /**
     * @param list<Uuid> $items
     *
     * @return bool whether a member has one of them
     */
    public function lock(RatingKind $kind, array $items): bool
    {
        return $this->table($kind)->lock($items);
    }

    private function table(RatingKind $kind): MemberItemTable
    {
        return match ($kind) {
            RatingKind::Song => new MemberItemTable($this->connection(), 'song_ratings', 'song_id'),
            RatingKind::Album => new MemberItemTable($this->connection(), 'album_ratings', 'album_id'),
            RatingKind::Artist => new MemberItemTable($this->connection(), 'artist_ratings', 'artist_id'),
        };
    }

    private function connection(): Connection
    {
        return $this->entityManager->getConnection();
    }
}
