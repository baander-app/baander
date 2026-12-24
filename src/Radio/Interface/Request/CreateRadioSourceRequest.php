<?php

declare(strict_types=1);

namespace App\Radio\Interface\Request;

use Cron\CronExpression;
use OpenApi\Spec as OA;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

#[OA\Schema(
    type: 'object',
    properties: [
        'name' => new OA\Schema(type: 'string'),
        'type' => new OA\Schema(type: 'string'),
        'syncUrl' => new OA\Schema(type: 'string'),
        'syncConfig' => new OA\Schema(
            type: 'object',
            additionalProperties: new OA\Schema(nullable: true),
            default: new \stdClass(),
        ),
        'syncSchedule' => new OA\Schema(
            description: 'Cron expression of the scheduled sync, kept to within 15 minutes; without one the source is only synced on request.',
            type: 'string',
            nullable: true,
            default: null,
        ),
    ],
    required: ['name', 'type', 'syncUrl'],
    component: 'CreateRadioSourceRequest',
)]
final readonly class CreateRadioSourceRequest
{
    /** @param array<string, mixed> $syncConfig */
    public function __construct(
        #[Assert\NotBlank]
        public string $name,

        #[Assert\NotBlank]
        public string $type,

        #[Assert\NotBlank]
        #[Assert\Url]
        public string $syncUrl,

        #[Assert\Type('array')]
        public array $syncConfig = [],

        public ?string $syncSchedule = null,
    ) {
    }

    #[Assert\Callback]
    public function validateSchedule(ExecutionContextInterface $context): void
    {
        if ($this->syncSchedule !== null && !CronExpression::isValidExpression($this->syncSchedule)) {
            $context->buildViolation('This value is not a cron expression.')->atPath('syncSchedule')->addViolation();
        }
    }
}
