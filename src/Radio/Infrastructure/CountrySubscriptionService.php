<?php

declare(strict_types=1);

namespace App\Radio\Infrastructure;

use App\Radio\Application\Command\SyncCountryStationsCommand;
use App\Radio\Application\Port\CountrySubscriptionPortInterface;
use App\Radio\Application\Port\StationSyncPortInterface;
use App\Radio\Domain\Model\CountrySubscription\CountrySubscription;
use App\Radio\Domain\Model\RadioSource\RadioSource;
use App\Radio\Domain\Repository\CountrySubscription\CountrySubscriptionRepositoryInterface;
use App\Radio\Domain\Repository\RadioSource\RadioSourceRepositoryInterface;
use App\Radio\Domain\ValueObject\SyncConfig;
use App\Radio\Application\Port\RadioPublicIdentityInterface;
use App\Shared\Application\Exception\ConflictException;
use App\Shared\Application\Exception\NotFoundException;
use App\Shared\Domain\Model\Uuid;
use Psr\Clock\ClockInterface;
use Symfony\Component\Messenger\MessageBusInterface;

final class CountrySubscriptionService implements CountrySubscriptionPortInterface
{
    public function __construct(
        private readonly CountrySubscriptionRepositoryInterface $repository,
        private readonly RadioPublicIdentityInterface $identities,
        private readonly RadioSourceRepositoryInterface $sourceRepository,
        private readonly StationSyncPortInterface $syncAdapter,
        private readonly MessageBusInterface $bus,
        private readonly ClockInterface $clock,
    ) {
    }

    private function ensureActiveSource(): RadioSource
    {
        $sources = $this->sourceRepository->findActive();
        if (!empty($sources)) {
            return reset($sources);
        }

        // No active source — auto-create the default IPRD source
        $source = RadioSource::create(
            name: 'IPRD',
            type: 'iprd',
            syncConfig: new SyncConfig(
                syncUrl: 'https://iprd-org.github.io/iprd',
                schedule: SyncConfig::DEFAULT_SCHEDULE,
                config: [],
            ),
        );
        $this->sourceRepository->save($source);

        return $source;
    }

    public function listSubscriptions(Uuid $userId): array
    {
        $subscriptions = $this->repository->findByUserId($userId);

        return array_map($this->subscriptionToArray(...), $subscriptions);
    }

    public function listSubscribedCountryCodes(): array
    {
        return $this->repository->findSubscribedCountryCodes();
    }

    public function subscribe(Uuid $userId, ?Uuid $sourceId, string $countryCode): array
    {
        // If no sourceId provided, auto-resolve to an active source (creating one if needed)
        if ($sourceId === null) {
            $source = $this->ensureActiveSource();
            $sourceId = $source->getId();
        }

        $existing = $this->repository->findByUserAndSourceAndCountry($userId, $sourceId, $countryCode);

        if ($existing !== null) {
            throw new ConflictException('Already subscribed to this country.');
        }

        $lastSyncedAt = $this->lastSyncedAt($sourceId, $countryCode);
        $subscription = CountrySubscription::create($userId, $sourceId, $countryCode);
        if ($lastSyncedAt !== null) {
            $subscription->markSynced($lastSyncedAt);
        }
        $this->repository->save($subscription);
        if ($lastSyncedAt === null) {
            $this->bus->dispatch(new SyncCountryStationsCommand($sourceId, $countryCode));
        }

        return $this->subscriptionToArray($subscription);
    }

    public function unsubscribe(Uuid $userId, Uuid $sourceId, string $countryCode): void
    {
        $subscription = $this->repository->findByUserAndSourceAndCountry($userId, $sourceId, $countryCode);

        if ($subscription !== null) {
            $this->repository->remove($subscription);
        }
    }

    public function queueDueSyncs(): int
    {
        $now = $this->clock->now();
        $schedules = [];
        foreach ($this->sourceRepository->findActive() as $source) {
            $schedules[$source->getId()->toString()] = $source->getSyncConfig();
        }

        $queued = 0;
        foreach ($this->repository->findCountrySyncs() as $sync) {
            $schedule = $schedules[$sync['sourceId']->toString()] ?? null;
            if ($schedule?->isDue($sync['lastSyncedAt'], $now) === true) {
                $this->bus->dispatch(new SyncCountryStationsCommand($sync['sourceId'], $sync['countryCode']));
                ++$queued;
            }
        }

        return $queued;
    }

    public function listAvailableCountries(): array
    {
        return $this->syncAdapter->fetchCountries();
    }

    private function lastSyncedAt(Uuid $sourceId, string $countryCode): ?\DateTimeImmutable
    {
        $syncs = array_map(
            static fn (CountrySubscription $subscription): ?\DateTimeImmutable => $subscription->getLastSyncedAt(),
            $this->repository->findBySourceAndCountry($sourceId, $countryCode),
        );

        return $syncs === [] ? null : max($syncs);
    }

    /**
     * @return array<string, mixed>
     */
    private function subscriptionToArray(CountrySubscription $subscription): array
    {
        return [
            'publicId' => $subscription->getPublicId()->toString(),
            'userId' => $this->identities->userPublicId($subscription->getUserId())->toString(),
            'sourceId' => ($this->sourceRepository->find($subscription->getSourceId())
                ?? throw new NotFoundException('Radio source not found.'))->getPublicId()->toString(),
            'countryCode' => $subscription->getCountryCode(),
            'lastSyncedAt' => $subscription->getLastSyncedAt()?->format(\DateTimeInterface::ATOM),
            'createdAt' => $subscription->getCreatedAt()->format(\DateTimeInterface::ATOM),
        ];
    }
}
