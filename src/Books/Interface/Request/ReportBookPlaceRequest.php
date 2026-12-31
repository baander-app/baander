<?php

declare(strict_types=1);

namespace App\Books\Interface\Request;

use App\Shared\Application\Exception\InvalidInputException;
use App\Shared\Interface\Exception\InvalidQueryParameter;
use App\Shared\Interface\Request\QueryParameters;
use DateTimeImmutable;
use OpenApi\Spec as OA;
use Symfony\Component\HttpFoundation\InputBag;
use Symfony\Component\Validator\Constraints as Assert;

#[OA\Schema(
    description: 'What of a book is in sight',
    type: 'object',
    properties: [
        'section' => new OA\Schema(type: 'integer', minimum: 1, description: 'The number of the section'),
        'character' => new OA\Schema(type: 'integer', minimum: 0, description: 'The first character in sight, counted from 0 in the section'),
        'end' => new OA\Schema(allOf: [new OA\Schema(ref: BookPlaceRequest::class)], description: 'The place behind the last character in sight, which can lie in a later section; at the end of a section it is that section with its length. The server tells by it whether the book was read'),
        'observedAt' => new OA\Schema(type: 'string', format: 'date-time', description: 'When the device showed the page, with a timezone and at most six fractional digits. The newest report wins, and a time in the future counts as now.'),
        'revision' => new OA\Schema(type: 'string', nullable: true, maxLength: 64, description: 'The `revision` of the book as the client loaded it. When the text has changed since, the answer is 409 with the reason `book_changed`, and the book has to be loaded again'),
    ],
    required: ['section', 'character', 'end', 'observedAt'],
    component: 'ReportBookPlaceRequest',
)]
final readonly class ReportBookPlaceRequest
{
    public function __construct(
        #[Assert\Positive]
        public int $section,
        #[Assert\PositiveOrZero]
        public int $character,
        #[Assert\Valid]
        public BookPlaceRequest $end,
        #[Assert\NotBlank]
        public string $observedAt,

        #[Assert\Length(max: 64)]
        public ?string $revision = null,
    ) {
    }

    /** @throws InvalidInputException */
    public function observedTime(): DateTimeImmutable
    {
        try {
            return QueryParameters::optionalDateTime(new InputBag(['observedAt' => $this->observedAt]), 'observedAt')
                ?? throw new InvalidInputException('The time of the report is required.');
        } catch (InvalidQueryParameter $error) {
            throw new InvalidInputException($error->getMessage(), ['observedAt' => [$error->getMessage()]], $error);
        }
    }
}
