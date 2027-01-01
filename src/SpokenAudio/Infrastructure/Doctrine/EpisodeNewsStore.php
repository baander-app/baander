<?php

declare(strict_types=1);

namespace App\SpokenAudio\Infrastructure\Doctrine;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\SpokenAudio\Application\DTO\NewestEpisode;
use App\SpokenAudio\Application\DTO\ShowBeforeFiling;
use App\SpokenAudio\Application\Port\EpisodeNewsStoreInterface;
use App\SpokenAudio\Domain\ValueObject\AudioCondition;
use DateTimeImmutable;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

/** SQL because DQL has no count over the rows that a limit leaves out. */
#[AsAlias(EpisodeNewsStoreInterface::class)]
final readonly class EpisodeNewsStore implements EpisodeNewsStoreInterface
{
    private const array PLAYABLE = [AudioCondition::Readable->value, AudioCondition::Awaited->value];

    public function __construct(private Connection $connection) {}

    #[\Override]
    public function newest(Uuid $show, DateTimeImmutable $now): ?DateTimeImmutable
    {
        $at = $this->connection->fetchOne(
            'SELECT max(published_at) FROM podcast_episodes WHERE show_id = :show AND published_at <= :now AND condition IN (:playable)',
            ['show' => $show->toString(), 'now' => $now, 'playable' => self::PLAYABLE],
            ['now' => Types::DATETIME_IMMUTABLE, 'playable' => ArrayParameterType::STRING],
        );

        return is_string($at) ? new DateTimeImmutable($at) : null;
    }

    #[\Override]
    public function since(ShowBeforeFiling $before): ?NewestEpisode
    {
        $row = $this->connection->fetchAssociative(
            <<<'SQL'
                SELECT public_id, title, count(*) OVER () AS count FROM podcast_episodes
                WHERE show_id = :show AND published_at >= :newest AND created_at >= :begun AND condition IN (:playable)
                ORDER BY published_at DESC, id DESC
                LIMIT 1
                SQL,
            [
                'show' => $before->show->toString(),
                'newest' => $before->newest,
                'begun' => $before->begun,
                'playable' => self::PLAYABLE,
            ],
            ['newest' => Types::DATETIME_IMMUTABLE, 'begun' => Types::DATETIME_IMMUTABLE, 'playable' => ArrayParameterType::STRING],
        );

        return $row === false ? null : new NewestEpisode(PublicId::fromString($row['public_id']), $row['title'], $row['count']);
    }

    #[\Override]
    public function listeners(Uuid $show): array
    {
        return array_map(Uuid::fromString(...), $this->connection->fetchFirstColumn(
            'SELECT user_id FROM podcast_show_choices WHERE show_id = :show AND notify ORDER BY user_id',
            ['show' => $show->toString()],
        ));
    }
}
