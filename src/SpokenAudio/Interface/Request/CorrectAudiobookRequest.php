<?php

declare(strict_types=1);

namespace App\SpokenAudio\Interface\Request;

use App\SpokenAudio\Application\Command\BookChange;
use OpenApi\Spec as OA;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Validator\Constraints as Assert;

#[OA\Schema(
    description: 'At least one field. One left out stays as it is, and null or an empty list empties it; only the title cannot be empty.',
    type: 'object',
    properties: [
        'title' => new OA\Schema(type: 'string', minLength: 1, maxLength: 500),
        'subtitle' => new OA\Schema(type: 'string', nullable: true, maxLength: 500),
        'authors' => new OA\Schema(type: 'array', items: new OA\Schema(type: 'string', maxLength: 500)),
        'narrators' => new OA\Schema(type: 'array', items: new OA\Schema(type: 'string', maxLength: 500)),
        'series' => new OA\Schema(type: 'string', nullable: true, maxLength: 500),
        'seriesPlace' => new OA\Schema(type: 'string', nullable: true, maxLength: 500, example: '2.5', description: 'The place in the series; it needs a series'),
        'year' => new OA\Schema(type: 'integer', nullable: true, minimum: 1000, maximum: 9999),
        'publisher' => new OA\Schema(type: 'string', nullable: true, maxLength: 500),
        'description' => new OA\Schema(type: 'string', nullable: true, maxLength: 20_000),
    ],
    component: 'CorrectAudiobookRequest',
)]
final readonly class CorrectAudiobookRequest
{
    /**
     * @param list<string>|null $authors
     * @param list<string>|null $narrators
     */
    public function __construct(
        public ?string $title = null,
        public ?string $subtitle = null,
        #[Assert\All([new Assert\Type('string')])]
        public ?array $authors = null,
        #[Assert\All([new Assert\Type('string')])]
        public ?array $narrators = null,
        public ?string $series = null,
        public ?string $seriesPlace = null,
        public ?int $year = null,
        public ?string $publisher = null,
        public ?string $description = null,
    ) {}

    /** @param Request $request the one this was read from, which alone tells null from a field left out */
    public function change(Request $request): BookChange
    {
        return new BookChange(array_intersect_key(get_object_vars($this), $request->getPayload()->all()));
    }
}
