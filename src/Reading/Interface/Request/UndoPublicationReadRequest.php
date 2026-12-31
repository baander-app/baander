<?php

declare(strict_types=1);

namespace App\Reading\Interface\Request;

use App\Reading\Application\Command\UndoPublicationReadCommand;
use App\Shared\Application\Exception\InvalidInputException;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Interface\Exception\InvalidQueryParameter;
use App\Shared\Interface\Request\QueryParameters;
use DateTimeImmutable;
use OpenApi\Spec as OA;
use Symfony\Component\HttpFoundation\InputBag;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

#[OA\Schema(
    description: 'The answer to the request that marked the issues as read; further fields of it are ignored',
    type: 'object',
    properties: [
        'readAt' => new OA\Schema(type: 'string', format: 'date-time'),
        'places' => new OA\Schema(
            type: 'array',
            maxItems: UndoPublicationReadCommand::MAX_PLACES,
            items: new OA\Schema(
                type: 'object',
                properties: [
                    'issue' => new OA\Schema(type: 'string', pattern: PublicId::SCHEMA_PATTERN),
                    'page' => new OA\Schema(type: 'integer', minimum: 1),
                ],
                required: ['issue', 'page'],
            ),
        ),
    ],
    required: ['readAt', 'places'],
    component: 'UndoPublicationReadRequest',
)]
final readonly class UndoPublicationReadRequest
{
    /** @param list<array{issue: string, page: int}> $places */
    public function __construct(
        #[Assert\NotBlank]
        public string $readAt,

        #[Assert\Count(max: UndoPublicationReadCommand::MAX_PLACES)]
        public array $places,
    ) {
    }

    #[Assert\Callback]
    public function validatePlaces(ExecutionContextInterface $context): void
    {
        foreach ($this->places as $index => $place) {
            if (!self::isPlace($place)) {
                $context->buildViolation('A place is the public ID of an issue and a page, counted from 1.')->atPath('places[' . $index . ']')->addViolation();

                return;
            }
        }
    }

    /** @throws InvalidInputException */
    public function readTime(): DateTimeImmutable
    {
        try {
            return QueryParameters::optionalDateTime(new InputBag(['readAt' => $this->readAt]), 'readAt')
                ?? throw new InvalidInputException('The time of the mark is required.');
        } catch (InvalidQueryParameter $error) {
            throw new InvalidInputException($error->getMessage(), ['readAt' => [$error->getMessage()]], $error);
        }
    }

    /** @return array<string, int> the page by the public ID of the issue */
    public function pages(): array
    {
        return array_column($this->places, 'page', 'issue');
    }

    private static function isPlace(mixed $place): bool
    {
        // A page is a number that the column can hold.
        return is_array($place)
            && is_string($place['issue'] ?? null) && preg_match(PublicId::REGEX, $place['issue']) === 1
            && is_int($place['page'] ?? null) && $place['page'] >= 1 && $place['page'] <= 2_147_483_647;
    }
}
