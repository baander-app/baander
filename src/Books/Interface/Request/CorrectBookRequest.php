<?php

declare(strict_types=1);

namespace App\Books\Interface\Request;

use App\Books\Application\Command\BookChange;
use OpenApi\Spec as OA;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Validator\Constraints as Assert;

#[OA\Schema(
    description: 'At least one field. One left out stays as it is, and null or an empty list empties it; only the title cannot be empty. A field with the value that it has already is confirmed, and leaves the review list.',
    type: 'object',
    properties: [
        'title' => new OA\Schema(type: 'string', minLength: 1, maxLength: BookChange::MAX_LENGTH),
        'authors' => new OA\Schema(type: 'array', nullable: true, items: new OA\Schema(type: 'string', maxLength: BookChange::MAX_LENGTH)),
        'series' => new OA\Schema(type: 'string', nullable: true, maxLength: BookChange::MAX_LENGTH),
        'seriesNumber' => new OA\Schema(type: 'string', nullable: true, maxLength: BookChange::MAX_LENGTH, example: '2.5', description: 'The number in the series; it needs a series'),
    ],
    component: 'CorrectBookRequest',
)]
final readonly class CorrectBookRequest
{
    /** @param list<string>|null $authors */
    public function __construct(
        public ?string $title = null,
        #[Assert\All([new Assert\Type('string')])]
        public ?array $authors = null,
        public ?string $series = null,
        public ?string $seriesNumber = null,
    ) {
    }

    /** @param Request $request the one this was read from, which alone tells null from a field left out */
    public function change(Request $request): BookChange
    {
        return new BookChange(array_intersect_key(get_object_vars($this), $request->getPayload()->all()));
    }
}
