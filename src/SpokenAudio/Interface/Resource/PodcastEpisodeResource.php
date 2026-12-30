<?php

declare(strict_types=1);

namespace App\SpokenAudio\Interface\Resource;

use App\Shared\Interface\Resource\AbstractResource;
use App\SpokenAudio\Application\Query\ListenedEpisode;
use App\SpokenAudio\Domain\ValueObject\DateSource;
use OpenApi\Spec as OA;

#[OA\Schema(
    description: 'A podcast episode as a member sees it',
    allOf: [
        new OA\Schema(ref: PodcastEpisodeSummaryResource::class),
        new OA\Schema(
            type: 'object',
            properties: [
                'listening' => new OA\Schema(ref: ListeningStateResource::class),
            ],
            required: ['listening'],
        ),
    ],
    component: 'PodcastEpisodeResource',
)]
final class PodcastEpisodeResource extends AbstractResource
{
    /**
     * @param ListenedEpisode $source
     *
     * @return array<string, mixed>
     */
    public static function from(mixed $source): array
    {
        $summary = PodcastEpisodeSummaryResource::from($source->summary);

        return [
            ...$summary,
            'publishedOn' => $source->summary->facts->date?->source === DateSource::File ? null : $summary['publishedOn'],
            'listening' => ListeningStateResource::from($source->listening),
        ];
    }
}
