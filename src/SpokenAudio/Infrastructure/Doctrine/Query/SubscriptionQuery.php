<?php

declare(strict_types=1);

namespace App\SpokenAudio\Infrastructure\Doctrine\Query;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use App\SpokenAudio\Application\DTO\PodcastLibrary;
use App\SpokenAudio\Application\Port\SubscriptionsInterface;
use App\SpokenAudio\Application\Query\RefusedPodcast;
use App\SpokenAudio\Application\Query\Subscription;
use App\SpokenAudio\Application\Query\Subscriptions;
use App\SpokenAudio\Application\Service\SubscriptionPermission;
use App\SpokenAudio\Domain\ValueObject\AwaitedState;
use App\SpokenAudio\Domain\ValueObject\FeedRefusal;
use App\SpokenAudio\Domain\ValueObject\SubscriptionRefusal;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

/** SQL because DQL cannot join the tables of two contexts without an association. */
#[AsAlias(SubscriptionsInterface::class)]
final readonly class SubscriptionQuery implements SubscriptionsInterface
{
    private const string FEEDS = <<<'SQL'
        SELECT show.public_id, show.title, library.id AS library_id, library.public_id AS library_public_id,
            feed.address, feed.read_at, feed.next_read_at, feed.failing_since, feed.failure
        FROM podcast_feeds feed
        JOIN podcast_shows show ON show.id = feed.show_id
        JOIN libraries library ON library.id = feed.library_id
        SQL;

    public function __construct(
        private Connection $connection,
        private SubscriptionPermission $permission,
    ) {}

    #[\Override]
    public function findLibrary(PublicId $library, LibraryReadScope $scope): ?PodcastLibrary
    {
        $row = $this->connection->fetchAssociative("SELECT id, kept FROM libraries WHERE public_id = :library AND type = 'podcast'", ['library' => $library->toString()]);
        $id = $row === false ? null : Uuid::fromString($row['id']);

        return $id === null || !$scope->allows($id) ? null : new PodcastLibrary($id, $row['kept']);
    }

    #[\Override]
    public function of(Uuid $member, LibraryReadScope $scope): Subscriptions
    {
        $isOpen = static fn (string $library): bool => $scope->allows(Uuid::fromString($library));
        $libraries = array_filter(
            $this->connection->fetchAllAssociative('SELECT id, public_id, name FROM libraries WHERE kept ORDER BY sort_order, name, id'),
            static fn (array $row): bool => $isOpen($row['id']),
        );
        $feeds = array_filter(
            $this->connection->fetchAllAssociative(self::FEEDS . ' WHERE feed.added_by = :member ORDER BY show.title, show.id', ['member' => $member->toString()]),
            static fn (array $row): bool => $isOpen($row['library_id']),
        );

        return new Subscriptions(
            $this->permission->refusal($member) === null,
            array_column($libraries, 'name', 'public_id'),
            array_map(self::subscription(...), $feeds) |> array_values(...),
            $this->connection->fetchOne('SELECT count(*) FROM podcast_awaited_subscriptions WHERE user_id = :member AND state = :waiting', ['member' => $member->toString(), 'waiting' => AwaitedState::Waiting->value]),
            array_map(
                static fn (array $row): RefusedPodcast => new RefusedPodcast($row['name'], $row['address'], FeedRefusal::tryFrom($row['reason']) ?? SubscriptionRefusal::from($row['reason'])),
                $this->connection->fetchAllAssociative(
                    'SELECT name, address, reason FROM podcast_awaited_subscriptions WHERE user_id = :member AND state = :refused ORDER BY created_at, id',
                    ['member' => $member->toString(), 'refused' => AwaitedState::Refused->value],
                ),
            ),
        );
    }

    #[\Override]
    public function ofShow(PublicId $show): ?Subscription
    {
        $row = $this->connection->fetchAssociative(self::FEEDS . ' WHERE show.public_id = :show', ['show' => $show->toString()]);

        return $row === false ? null : self::subscription($row);
    }

    /** @param array<string, mixed> $row */
    private static function subscription(array $row): Subscription
    {
        $time = static fn (?string $at): ?DateTimeImmutable => $at === null ? null : new DateTimeImmutable($at);

        return new Subscription(
            showPublicId: $row['public_id'],
            title: $row['title'],
            libraryPublicId: $row['library_public_id'],
            address: $row['address'],
            readAt: $time($row['read_at']),
            nextReadAt: $time($row['next_read_at']),
            failingSince: $time($row['failing_since']),
            failure: $row['failure'] === null ? null : FeedRefusal::from($row['failure']),
        );
    }
}
