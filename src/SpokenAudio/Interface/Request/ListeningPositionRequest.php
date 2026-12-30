<?php

declare(strict_types=1);

namespace App\SpokenAudio\Interface\Request;

use App\Shared\Application\Exception\InvalidInputException;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Interface\Exception\InvalidQueryParameter;
use App\Shared\Interface\Request\QueryParameters;
use DateTimeImmutable;
use OpenApi\Spec as OA;
use Symfony\Component\HttpFoundation\InputBag;
use Symfony\Component\Validator\Constraints as Assert;

#[OA\Schema(
    type: 'object',
    properties: [
        'file' => new OA\Schema(type: 'string', pattern: PublicId::SCHEMA_PATTERN, description: 'The file that plays, one of those of the book, or the ID of the episode'),
        'offsetMs' => new OA\Schema(type: 'integer', format: 'int64', minimum: 0, description: 'From the beginning of the file. An offset past its end counts as the end'),
        'observedAt' => new OA\Schema(type: 'string', format: 'date-time', description: 'When the device was there, with a timezone and at most six fractional digits. The newest report wins, and a time in the future counts as now.'),
    ],
    required: ['file', 'offsetMs', 'observedAt'],
    component: 'ListeningPositionRequest',
)]
final readonly class ListeningPositionRequest
{
    public function __construct(
        #[Assert\Regex(PublicId::REGEX)]
        public string $file,
        #[Assert\PositiveOrZero]
        public int $offsetMs,
        #[Assert\NotBlank]
        public string $observedAt,
    ) {}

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
