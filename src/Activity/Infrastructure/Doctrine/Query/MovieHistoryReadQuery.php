<?php

declare(strict_types=1);

namespace App\Activity\Infrastructure\Doctrine\Query;

use App\Activity\Application\Port\MovieHistoryReadInterface;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

final readonly class MovieHistoryReadQuery implements MovieHistoryReadInterface
{
    public function __construct(private Connection $connection) {}

    public function candidates(Uuid $member, int $offset, int $limit): array
    {
        $ids = $this->connection->fetchFirstColumn(
            'SELECT movie.public_id
             FROM media_activities activity
             JOIN movies movie ON movie.id = activity.movie_id
             WHERE activity.user_id = :member AND activity.last_played_at IS NOT NULL
             GROUP BY movie.public_id
             ORDER BY MAX(activity.last_played_at) DESC, movie.public_id
             LIMIT :limit OFFSET :offset',
            ['member' => $member->toString(), 'limit' => $limit, 'offset' => $offset],
            ['member' => ParameterType::STRING, 'limit' => ParameterType::INTEGER, 'offset' => ParameterType::INTEGER],
        );

        return array_map(static fn (mixed $id): PublicId => PublicId::fromString((string) $id), $ids);
    }
}
