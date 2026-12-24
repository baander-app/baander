<?php

declare(strict_types=1);

namespace App\Radio\Application\Port;

use App\Shared\Application\Exception\ConflictException;
use App\Shared\Domain\Model\Uuid;

interface CountrySubscriptionPortInterface
{
    /**
     * @return list<array<string, mixed>>
     */
    public function listSubscriptions(Uuid $userId): array;

    /**
     * The country codes any user subscribes to, each once, in alphabetical order.
     *
     * @return list<string>
     */
    public function listSubscribedCountryCodes(): array;

    /**
     * Subscribes the user, and queues the country's first station sync when nobody has synced it
     * from that source yet.
     *
     * @return array<string, mixed>
     *
     * @throws ConflictException when the user already subscribes to the country from that source
     */
    public function subscribe(Uuid $userId, ?Uuid $sourceId, string $countryCode): array;

    public function unsubscribe(Uuid $userId, Uuid $sourceId, string $countryCode): void;

    /**
     * Queues the station sync of each subscribed country of an active source whose schedule has
     * come due since the country's last sync.
     *
     * @return int the number of countries queued
     */
    public function queueDueSyncs(): int;

    /**
     * @return list<array<string, mixed>>
     */
    public function listAvailableCountries(): array;
}
