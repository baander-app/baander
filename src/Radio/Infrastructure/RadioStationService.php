<?php

declare(strict_types=1);

namespace App\Radio\Infrastructure;

use App\Radio\Application\DTO\RadioStationPage;
use App\Radio\Application\Port\RadioStationPortInterface;
use App\Radio\Application\Port\StationSyncPortInterface;
use App\Radio\Domain\Model\RadioStation\RadioStation;
use App\Radio\Domain\Model\RadioStation\Stream;
use App\Radio\Domain\Repository\CountrySubscription\CountrySubscriptionRepositoryInterface;
use App\Radio\Domain\Repository\RadioSource\RadioSourceRepositoryInterface;
use App\Radio\Domain\Repository\RadioStation\RadioStationRepositoryInterface;
use App\Shared\Application\Exception\NotFoundException;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use RuntimeException;

final class RadioStationService implements RadioStationPortInterface
{
    public function __construct(
        private readonly RadioStationRepositoryInterface $stationRepository,
        private readonly RadioSourceRepositoryInterface $sourceRepository,
        private readonly StationSyncPortInterface $syncAdapter,
        private readonly CountrySubscriptionRepositoryInterface $subscriptionRepository,
    ) {
    }

    public function findByPublicId(PublicId $publicId): ?RadioStation
    {
        return $this->stationRepository->findByPublicId($publicId);
    }

    public function listStations(?string $countryCode, ?string $query, array $publicIds, int $limit, int $offset): RadioStationPage
    {
        return new RadioStationPage(
            array_map($this->stationToArray(...), $this->stationRepository->findMatching($countryCode, $query, $publicIds, $limit, $offset)),
            $this->stationRepository->countMatching($countryCode, $query, $publicIds),
        );
    }

    public function getStation(Uuid $stationId): array
    {
        $station = $this->stationRepository->find($stationId);

        if ($station === null) {
            throw new RuntimeException('Station not found.');
        }

        return $this->stationToArray($station);
    }

    public function syncCountryStations(Uuid $sourceId, string $countryCode): int
    {
        $source = $this->sourceRepository->find($sourceId);

        if ($source === null) {
            throw new RuntimeException('Radio source not found.');
        }

        $rawStations = $this->syncAdapter->fetchStationsByCountry($countryCode);
        $count = 0;

        foreach ($rawStations as $raw) {
            $externalId = (string) ($raw['external_id'] ?? $raw['id'] ?? '');
            $existing = $this->stationRepository->findBySourceAndExternalId($sourceId, $externalId);

            $streams = array_map(fn (array $s) => new Stream(
                url: $s['url'],
                format: $s['format'] ?? 'unknown',
                bitrate: (int) ($s['bitrate'] ?? 0),
                reliability: (float) ($s['reliability'] ?? 1.0),
            ), $raw['streams'] ?? []);

            if ($existing !== null) {
                $existing->updateDetails(
                    name: $raw['name'] ?? $existing->getName(),
                    streams: $streams,
                    genres: $raw['genres'] ?? $existing->getGenres(),
                    tags: $raw['tags'] ?? $existing->getTags(),
                    language: $raw['language'] ?? $existing->getLanguage(),
                    logo: $raw['logo'] ?? $existing->getLogo(),
                    website: $raw['website'] ?? $existing->getWebsite(),
                    lastCheckedAt: new \DateTimeImmutable(),
                );
                $this->stationRepository->save($existing);
            } else {
                $station = RadioStation::create(
                    sourceId: $sourceId,
                    externalId: $externalId,
                    name: $raw['name'] ?? 'Unknown',
                    country: $countryCode,
                    streams: $streams,
                    language: $raw['language'] ?? null,
                    genres: $raw['genres'] ?? [],
                    tags: $raw['tags'] ?? [],
                    logo: $raw['logo'] ?? null,
                    website: $raw['website'] ?? null,
                );
                $this->stationRepository->save($station);
            }

            $count++;
        }

        $syncedAt = new \DateTimeImmutable();
        foreach ($this->subscriptionRepository->findBySourceAndCountry($sourceId, $countryCode) as $subscription) {
            $subscription->markSynced($syncedAt);
            $this->subscriptionRepository->save($subscription);
        }

        return $count;
    }

    /**
     * @return array<string, mixed>
     */
    private function stationToArray(RadioStation $station): array
    {
        return [
            'publicId' => $station->getPublicId()->toString(),
            'sourceId' => ($this->sourceRepository->find($station->getSourceId())
                ?? throw new NotFoundException('Radio source not found.'))->getPublicId()->toString(),
            'externalId' => $station->getExternalId(),
            'name' => $station->getName(),
            'country' => $station->getCountry(),
            'language' => $station->getLanguage(),
            'genres' => $station->getGenres(),
            'tags' => $station->getTags(),
            'streams' => array_map(fn (Stream $s) => [
                'url' => $s->url,
                'format' => $s->format,
                'bitrate' => $s->bitrate,
                'reliability' => $s->reliability,
            ], $station->getStreams()),
            'logo' => $station->getLogo(),
            'website' => $station->getWebsite(),
            'lastCheckedAt' => $station->getLastCheckedAt()?->format(\DateTimeInterface::ATOM),
            'createdAt' => $station->getCreatedAt()->format(\DateTimeInterface::ATOM),
            'updatedAt' => $station->getUpdatedAt()->format(\DateTimeInterface::ATOM),
        ];
    }
}
