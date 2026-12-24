<?php

declare(strict_types=1);

namespace App\Radio\Domain\Repository\CountrySubscription;

use App\Radio\Domain\Model\CountrySubscription\CountrySubscription;
use App\Shared\Domain\Model\Uuid;
use DateTimeImmutable;

interface CountrySubscriptionRepositoryInterface
{
    public function find(Uuid $id): ?CountrySubscription;

    /** @return list<CountrySubscription> */
    public function findByUserId(Uuid $userId): array;

    /**
     * The country codes at least one user subscribes to, each once, in alphabetical order.
     *
     * @return list<string>
     */
    public function findSubscribedCountryCodes(): array;

    public function findByUserAndSourceAndCountry(Uuid $userId, Uuid $sourceId, string $countryCode): ?CountrySubscription;

    /** @return list<CountrySubscription> every user's subscription to the country from that source */
    public function findBySourceAndCountry(Uuid $sourceId, string $countryCode): array;

    /**
     * Each subscribed country once per source, with the time of its last station sync.
     *
     * @return list<array{sourceId: Uuid, countryCode: string, lastSyncedAt: ?DateTimeImmutable}>
     */
    public function findCountrySyncs(): array;

    public function save(CountrySubscription $subscription): void;

    public function remove(CountrySubscription $subscription): void;
}
