<?php

declare(strict_types=1);

namespace App\SpokenAudio\Interface\Request;

use App\SpokenAudio\Application\Command\EpisodeChange;
use OpenApi\Spec as OA;
use Symfony\Component\HttpFoundation\Request;

#[OA\Schema(
    description: 'At least one field. One left out stays as it is, and null empties it; the title and the date cannot be empty.',
    type: 'object',
    properties: [
        'title' => new OA\Schema(type: 'string', minLength: 1, maxLength: 500),
        'date' => new OA\Schema(type: 'string', format: 'date'),
        'season' => new OA\Schema(type: 'integer', nullable: true, minimum: 0, maximum: 99_999),
        'number' => new OA\Schema(type: 'integer', nullable: true, minimum: 0, maximum: 99_999),
        'description' => new OA\Schema(type: 'string', nullable: true, maxLength: 20_000),
    ],
    component: 'CorrectPodcastEpisodeRequest',
)]
final readonly class CorrectPodcastEpisodeRequest
{
    public function __construct(
        public ?string $title = null,
        public ?string $date = null,
        public ?int $season = null,
        public ?int $number = null,
        public ?string $description = null,
    ) {}

    /** @param Request $request the one this was read from, which alone tells null from a field left out */
    public function change(Request $request): EpisodeChange
    {
        return new EpisodeChange(array_intersect_key(get_object_vars($this), $request->getPayload()->all()));
    }
}
