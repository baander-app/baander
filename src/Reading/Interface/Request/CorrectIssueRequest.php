<?php

declare(strict_types=1);

namespace App\Reading\Interface\Request;

use App\Reading\Application\Command\IssueDesignationChange;
use App\Shared\Domain\Model\PublicId;
use OpenApi\Spec as OA;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Validator\Constraints as Assert;

#[OA\Schema(
    description: 'A field left out stays as it is, and null empties a date, week, number, year or name. An empty object confirms the designation as it is, so that an issue without one leaves the review list.',
    type: 'object',
    properties: [
        'date' => new OA\Schema(type: 'string', nullable: true, pattern: '^\d{4}-\d{2}(-\d{2})?$', example: '2026-12-17', description: 'A day, or a month such as 2027-01'),
        'week' => new OA\Schema(type: 'integer', nullable: true, minimum: 1, maximum: 53, description: 'The ISO week; it needs a year, or a date that has one'),
        'number' => new OA\Schema(type: 'integer', nullable: true, minimum: 0),
        'year' => new OA\Schema(type: 'integer', nullable: true, minimum: 1000, maximum: 9999, description: 'The year of the week or the number'),
        'name' => new OA\Schema(type: 'string', nullable: true, minLength: 1, maxLength: 500, description: 'The name of the story that the issue tells'),
        'publication' => new OA\Schema(type: 'string', pattern: PublicId::SCHEMA_PATTERN, description: 'The title of the same library to move the issue to'),
        'newPublicationTitle' => new OA\Schema(type: 'string', minLength: 1, description: 'A new title to move the issue to; not together with `publication`'),
    ],
    component: 'CorrectIssueRequest',
)]
final readonly class CorrectIssueRequest
{
    public function __construct(
        public ?string $date = null,
        public ?int $week = null,
        public ?int $number = null,
        public ?int $year = null,
        #[Assert\NotBlank(allowNull: true, normalizer: 'mb_trim')]
        #[Assert\Length(max: 500)]
        public ?string $name = null,
        #[Assert\NotBlank(allowNull: true)]
        #[Assert\Regex(pattern: PublicId::REGEX)]
        public ?string $publication = null,
        public ?string $newPublicationTitle = null,
    ) {
    }

    /** @param Request $request the one this was read from, which alone tells null from a field left out */
    public function designation(Request $request): IssueDesignationChange
    {
        return new IssueDesignationChange(array_intersect_key(
            ['date' => $this->date, 'week' => $this->week, 'number' => $this->number, 'year' => $this->year, 'name' => $this->name],
            $request->getPayload()->all(),
        ));
    }
}
