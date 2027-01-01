<?php

declare(strict_types=1);

namespace App\SpokenAudio\Infrastructure\Doctrine;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\SpokenAudio\Application\DTO\AwaitedSubscription;
use App\SpokenAudio\Application\DTO\BroughtPodcast;
use App\SpokenAudio\Application\Port\AwaitedSubscriptionsInterface;
use App\SpokenAudio\Domain\ValueObject\AwaitedState;
use App\SpokenAudio\Domain\ValueObject\FeedAddress;
use App\SpokenAudio\Domain\ValueObject\FeedRefusal;
use App\SpokenAudio\Domain\ValueObject\SubscriptionRefusal;
use DateTimeImmutable;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

/**
 * SQL because a list is filed in one statement, and a turn is taken where DQL has no lock that passes held rows. The
 * statements for several rows pass those too: only the deletion of their library holds any, and it ends them itself.
 */
#[AsAlias(AwaitedSubscriptionsInterface::class)]
final readonly class AwaitedSubscriptionStore implements AwaitedSubscriptionsInterface
{
    /** In which the server has asked for a podcast, or its worker is gone. */
    private const string PAUSE = '+10 minutes';
    private const string REFUSED = "state = 'refused', reason = :reason, next_try_at = NULL";

    public function __construct(private Connection $connection) {}

    #[\Override]
    public function known(Uuid $library, array $digests): array
    {
        return $this->connection->fetchFirstColumn(
            'SELECT address_digest FROM podcast_feeds WHERE library_id = :library AND address_digest IN (:digests)',
            ['library' => $library->toString(), 'digests' => $digests],
            ['digests' => ArrayParameterType::STRING],
        );
    }

    #[\Override]
    public function countBeside(Uuid $member, Uuid $library, array $digests): int
    {
        return $this->connection->fetchOne(
            'SELECT count(*) FROM podcast_awaited_subscriptions WHERE user_id = :member AND NOT (library_id = :library AND address_digest IN (:digests))',
            ['member' => $member->toString(), 'library' => $library->toString(), 'digests' => $digests],
            ['digests' => ArrayParameterType::STRING],
        );
    }

    #[\Override]
    public function add(Uuid $member, Uuid $library, array $podcasts, DateTimeImmutable $now): void
    {
        $this->connection->executeStatement(
            <<<'SQL'
                INSERT INTO podcast_awaited_subscriptions AS awaited (id, user_id, library_id, name, address, address_digest, state, reason, next_try_at, created_at)
                SELECT podcast.id, :member, :library, podcast.name, podcast.address, podcast.digest,
                    CASE WHEN podcast.reason IS NULL THEN 'waiting' ELSE 'refused' END, podcast.reason, CASE WHEN podcast.reason IS NULL THEN CAST(:now AS timestamptz) END, :now
                FROM jsonb_to_recordset(CAST(:podcasts AS jsonb)) AS podcast (id uuid, name text, address text, digest text, reason text)
                ON CONFLICT (user_id, library_id, address_digest) DO UPDATE SET
                    name = EXCLUDED.name, state = EXCLUDED.state, reason = EXCLUDED.reason, next_try_at = EXCLUDED.next_try_at, tries = 0
                WHERE awaited.state = 'refused'
                SQL,
            [
                'member' => $member->toString(),
                'library' => $library->toString(),
                'podcasts' => array_map(static fn (BroughtPodcast $podcast): array => [
                    'id' => Uuid::v7()->toString(),
                    'name' => $podcast->name,
                    'address' => $podcast->address instanceof FeedAddress ? $podcast->address->url : null,
                    'digest' => $podcast->digest,
                    'reason' => $podcast->address instanceof FeedRefusal ? $podcast->address->value : null,
                ], $podcasts),
                'now' => $now,
            ],
            ['podcasts' => Types::JSON, 'now' => Types::DATETIME_IMMUTABLE],
        );
    }

    #[\Override]
    public function drop(Uuid $member, Uuid $library, array $digests): void
    {
        $this->connection->executeStatement(
            'DELETE FROM podcast_awaited_subscriptions WHERE id IN (SELECT id FROM podcast_awaited_subscriptions'
            . ' WHERE user_id = :member AND library_id = :library AND address_digest IN (:digests) ORDER BY id FOR UPDATE SKIP LOCKED)',
            ['member' => $member->toString(), 'library' => $library->toString(), 'digests' => $digests],
            ['digests' => ArrayParameterType::STRING],
        );
    }

    #[\Override]
    public function take(Uuid $member, DateTimeImmutable $now): ?AwaitedSubscription
    {
        $this->change(
            self::REFUSED,
            "user_id = :member AND state = 'waiting' AND next_try_at <= :now AND tries >= " . self::MOST_TRIES,
            ['member' => $member->toString(), 'now' => $now, 'reason' => FeedRefusal::NoAnswer->value],
        );
        $row = $this->connection->fetchAssociative(
            <<<'SQL'
                WITH next AS (
                    SELECT id FROM podcast_awaited_subscriptions WHERE user_id = :member AND state = 'waiting' AND next_try_at <= :now
                    ORDER BY next_try_at, id LIMIT 1 FOR UPDATE SKIP LOCKED
                )
                UPDATE podcast_awaited_subscriptions awaited SET tries = tries + 1, next_try_at = :again
                FROM next, libraries library
                WHERE awaited.id = next.id AND library.id = awaited.library_id
                RETURNING awaited.id, awaited.library_id, library.public_id, awaited.address, awaited.tries
                SQL,
            ['member' => $member->toString(), 'now' => $now, 'again' => $now->modify(self::PAUSE)],
            ['now' => Types::DATETIME_IMMUTABLE, 'again' => Types::DATETIME_IMMUTABLE],
        );

        return $row === false ? null : new AwaitedSubscription(
            Uuid::fromString($row['id']),
            Uuid::fromString($row['library_id']),
            PublicId::fromString($row['public_id']),
            FeedAddress::stored($row['address']),
            $row['tries'],
        );
    }

    #[\Override]
    public function isDue(Uuid $member, DateTimeImmutable $now): bool
    {
        return $this->connection->fetchOne(
            "SELECT EXISTS (SELECT 1 FROM podcast_awaited_subscriptions WHERE user_id = :member AND state = 'waiting' AND next_try_at <= :now)",
            ['member' => $member->toString(), 'now' => $now],
            ['now' => Types::DATETIME_IMMUTABLE],
        );
    }

    #[\Override]
    public function end(AwaitedSubscription $awaited): void
    {
        $this->connection->executeStatement('DELETE FROM podcast_awaited_subscriptions WHERE id = :id', ['id' => $awaited->id->toString()]);
    }

    #[\Override]
    public function refuse(AwaitedSubscription $awaited, FeedRefusal|SubscriptionRefusal $reason): void
    {
        $this->change(self::REFUSED, 'id = :id', ['id' => $awaited->id->toString(), 'reason' => $reason->value]);
    }

    #[\Override]
    public function refuseWaiting(Uuid $member, ?Uuid $library, SubscriptionRefusal $reason): void
    {
        $this->change(
            self::REFUSED,
            "user_id = :member AND state = 'waiting' AND library_id = COALESCE(CAST(:library AS uuid), library_id)",
            ['member' => $member->toString(), 'library' => $library?->toString(), 'reason' => $reason->value],
        );
    }

    #[\Override]
    public function remove(Uuid $member, AwaitedState $state): void
    {
        $this->connection->executeStatement(
            'DELETE FROM podcast_awaited_subscriptions WHERE id IN (SELECT id FROM podcast_awaited_subscriptions WHERE user_id = :member AND state = :state ORDER BY id FOR UPDATE SKIP LOCKED)',
            ['member' => $member->toString(), 'state' => $state->value],
        );
    }

    #[\Override]
    public function due(DateTimeImmutable $now): array
    {
        return array_map(Uuid::fromString(...), $this->connection->fetchFirstColumn(
            "SELECT DISTINCT user_id FROM podcast_awaited_subscriptions WHERE state = 'waiting' AND next_try_at <= :now",
            ['now' => $now],
            ['now' => Types::DATETIME_IMMUTABLE],
        ));
    }

    /** @param array<string, mixed> $parameters */
    private function change(string $change, string $condition, array $parameters): void
    {
        $this->connection->executeStatement(
            "UPDATE podcast_awaited_subscriptions SET {$change} WHERE id IN (SELECT id FROM podcast_awaited_subscriptions WHERE {$condition} ORDER BY id FOR UPDATE SKIP LOCKED)",
            $parameters,
            array_intersect_key(['now' => Types::DATETIME_IMMUTABLE], $parameters),
        );
    }
}
