<?php

declare(strict_types=1);

namespace App\SpokenAudio\Interface\Request;

use App\SpokenAudio\Application\Command\ShowChange;
use OpenApi\Spec as OA;
use Symfony\Component\HttpFoundation\Request;

#[OA\Schema(
    description: 'At least one field. One left out stays as it is, and null empties it; only the title cannot be empty.',
    type: 'object',
    properties: [
        'title' => new OA\Schema(type: 'string', minLength: 1, maxLength: 500),
        'author' => new OA\Schema(type: 'string', nullable: true, maxLength: 500),
        'description' => new OA\Schema(type: 'string', nullable: true, maxLength: 20_000),
    ],
    component: 'CorrectPodcastShowRequest',
)]
final readonly class CorrectPodcastShowRequest
{
    public function __construct(
        public ?string $title = null,
        public ?string $author = null,
        public ?string $description = null,
    ) {}

    /** @param Request $request the one this was read from, which alone tells null from a field left out */
    public function change(Request $request): ShowChange
    {
        return new ShowChange(array_intersect_key(get_object_vars($this), $request->getPayload()->all()));
    }
}
