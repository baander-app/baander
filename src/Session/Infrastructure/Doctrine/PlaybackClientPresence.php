<?php

declare(strict_types=1);

namespace App\Session\Infrastructure\Doctrine;

use App\Session\Application\Port\PlaybackClientPresenceInterface;
use App\Session\Infrastructure\Doctrine\Entity\PlaybackDestinationEntity;
use App\Session\Infrastructure\Doctrine\Entity\PlaybackDestinationIncarnationEntity;
use App\Shared\Domain\Model\Uuid;
use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;

/**
 * A registration stops being available when it lapses or when it is retired, whichever comes
 * first; the destination was last available when the latest of its registrations stopped being.
 * The database clock judges the absence, as it stamps every registration.
 */
final readonly class PlaybackClientPresence implements PlaybackClientPresenceInterface
{
    /** Clients bound into one statement, two parameters each. */
    private const int LOOKUP_BATCH = 500;

    public function __construct(private EntityManagerInterface $entityManager) {}

    public function unregistered(array $clients): array
    {
        $registered = [];
        foreach (array_chunk($this->named($clients), self::LOOKUP_BATCH, preserve_keys: true) as $batch) {
            $present = $this->present($batch);
            foreach ($batch as $key => [$owner, $endpoint]) {
                if (isset($present[$owner][$endpoint])) {
                    $registered[$key] = true;
                }
            }
        }

        return array_map(static fn(): bool => true, array_diff_key($clients, $registered));
    }

    /**
     * @param array<array-key, array{Uuid|string, string}> $clients owner and endpoint UUIDs
     *
     * @return array<array-key, array{string, string}> the pairs whose identities are UUIDs
     */
    private function named(array $clients): array
    {
        $named = [];
        foreach ($clients as $key => [$ownerId, $endpointId]) {
            // A client that names its streams with anything but a UUID has no destination.
            try {
                $named[$key] = [self::uuid($ownerId), self::uuid($endpointId)];
            } catch (InvalidArgumentException) {
            }
        }

        return $named;
    }

    /**
     * The destinations the owner already has, one read for every client in the batch.
     *
     * @param array<array-key, array{string, string}> $clients owner and endpoint UUIDs
     *
     * @return array<string, array<string, true>> the present destinations, by owner and endpoint
     */
    private function present(array $clients): array
    {
        $rows = $this->entityManager->createQuery(
            'SELECT d.userId AS owner, d.endpointId AS endpoint'
            . ' FROM ' . PlaybackDestinationEntity::class . ' d'
            . ' WHERE d.userId IN (:owners) AND d.endpointId IN (:endpoints)'
            . ' GROUP BY d.userId, d.endpointId',
        )->setParameters([
            'owners' => array_column($clients, 0) |> array_unique(...) |> array_values(...),
            'endpoints' => array_column($clients, 1) |> array_unique(...) |> array_values(...),
        ])->getArrayResult();
        $present = [];
        foreach ($rows as $row) {
            $present[self::uuid($row['owner'])][self::uuid($row['endpoint'])] = true;
        }

        return $present;
    }

    public function gone(array $clients, int $absentSeconds): array
    {
        if ($absentSeconds < 0) {
            throw new InvalidArgumentException('An absence cannot be negative.');
        }
        $named = $this->named($clients);
        $gone = [];
        foreach (array_chunk($named, self::LOOKUP_BATCH, preserve_keys: true) as $batch) {
            $absent = $this->absent($batch, $absentSeconds);
            foreach ($batch as $key => [$owner, $endpoint]) {
                if (isset($absent[$owner][$endpoint])) {
                    $gone[$key] = true;
                }
            }
        }

        return $gone;
    }

    /**
     * Owners and endpoints are matched as two lists, so the read may also return an owner's
     * destination under another client's endpoint; the caller keeps only the pairs it asked for.
     *
     * @param array<array-key, array{string, string}> $clients owner and endpoint UUIDs
     *
     * @return array<string, array<string, true>> the absent destinations, by owner and endpoint
     */
    private function absent(array $clients, int $absentSeconds): array
    {
        $rows = $this->entityManager->createQuery(
            'SELECT d.userId AS owner, d.endpointId AS endpoint'
            . ' FROM ' . PlaybackDestinationIncarnationEntity::class . ' i JOIN ' . PlaybackDestinationEntity::class . ' d WITH d.id = i.destinationId'
            . ' WHERE d.userId IN (:owners) AND d.endpointId IN (:endpoints)'
            . ' GROUP BY d.userId, d.endpointId'
            . ' HAVING MAX(CASE WHEN i.retiredAt IS NOT NULL AND i.retiredAt < i.expiresAt THEN i.retiredAt ELSE i.expiresAt END)'
            . sprintf(" <= DATE_SUB(CURRENT_TIMESTAMP(), %d, 'second')", $absentSeconds),
        )->setParameters([
            'owners' => array_column($clients, 0) |> array_unique(...) |> array_values(...),
            'endpoints' => array_column($clients, 1) |> array_unique(...) |> array_values(...),
        ])->getArrayResult();
        $absent = [];
        foreach ($rows as $row) {
            $absent[self::uuid($row['owner'])][self::uuid($row['endpoint'])] = true;
        }

        return $absent;
    }

    /** PostgreSQL reads a UUID in either case and writes it in lower case. */
    private static function uuid(mixed $value): string
    {
        $uuid = $value instanceof Uuid ? $value : Uuid::fromString((string) $value);

        return strtolower($uuid->toString());
    }
}
