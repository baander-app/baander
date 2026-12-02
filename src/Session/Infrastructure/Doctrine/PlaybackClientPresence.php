<?php

declare(strict_types=1);

namespace App\Session\Infrastructure\Doctrine;

use App\Session\Application\Port\PlaybackClientPresenceInterface;
use App\Session\Infrastructure\Doctrine\Entity\PlaybackDestinationEntity;
use App\Session\Infrastructure\Doctrine\Entity\PlaybackDestinationIncarnationEntity;
use App\Shared\Domain\Model\Uuid;
use Doctrine\ORM\EntityManagerInterface;

/**
 * A registration stops being available when it lapses or when it is retired, whichever comes
 * first; the destination was last available when the latest of its registrations stopped being.
 * The database clock judges the absence, as it stamps every registration.
 */
final readonly class PlaybackClientPresence implements PlaybackClientPresenceInterface
{
    public function __construct(private EntityManagerInterface $entityManager) {}

    public function isGone(Uuid $ownerId, string $endpointId, int $absentSeconds): bool
    {
        if ($absentSeconds < 0) {
            throw new \InvalidArgumentException('An absence cannot be negative.');
        }
        // A client that names its streams with anything but a UUID has no destination.
        try {
            $endpoint = Uuid::fromString($endpointId)->toString();
        } catch (\InvalidArgumentException) {
            return false;
        }
        $row = $this->entityManager->createQuery(
            'SELECT MAX(CASE WHEN i.retiredAt IS NOT NULL AND i.retiredAt < i.expiresAt THEN i.retiredAt ELSE i.expiresAt END) AS lastAvailable,'
            . ' CURRENT_TIMESTAMP() AS now'
            . ' FROM ' . PlaybackDestinationIncarnationEntity::class . ' i JOIN ' . PlaybackDestinationEntity::class . ' d WITH d.id = i.destinationId'
            . ' WHERE d.userId = :owner AND d.endpointId = :endpoint',
        )->setParameters([
            'owner' => $ownerId->toString(),
            'endpoint' => $endpoint,
        ])->getSingleResult();
        if ($row['lastAvailable'] === null) {
            return false;
        }
        $lastAvailable = new \DateTimeImmutable($row['lastAvailable']);
        $now = new \DateTimeImmutable($row['now']);

        return $lastAvailable <= $now->modify(sprintf('-%d seconds', $absentSeconds));
    }
}
