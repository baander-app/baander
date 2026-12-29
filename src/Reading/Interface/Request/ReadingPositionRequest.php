<?php

declare(strict_types=1);

namespace App\Reading\Interface\Request;

use App\Shared\Application\Exception\InvalidInputException;
use App\Shared\Interface\Exception\InvalidQueryParameter;
use App\Shared\Interface\Request\QueryParameters;
use DateTimeImmutable;
use OpenApi\Spec as OA;
use Symfony\Component\HttpFoundation\InputBag;
use Symfony\Component\Validator\Constraints as Assert;

#[OA\Schema(
    type: 'object',
    properties: [
        'page' => new OA\Schema(type: 'integer', minimum: 1, description: 'The page that was shown, counted from 1; the higher one of a spread. A page past the end counts as the last.'),
        'observedAt' => new OA\Schema(type: 'string', format: 'date-time', description: 'When the device showed the page, with a timezone and at most six fractional digits. The newest report wins, and a time in the future counts as now.'),
    ],
    required: ['page', 'observedAt'],
    component: 'ReadingPositionRequest',
)]
final readonly class ReadingPositionRequest
{
    public function __construct(
        #[Assert\Positive]
        public int $page,
        #[Assert\NotBlank]
        public string $observedAt,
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
