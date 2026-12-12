<?php

declare(strict_types=1);

namespace App\Party\Interface\Request;

use App\Party\Application\DTO\PartyMediaType;
use App\Shared\Domain\Model\PublicId;
use Symfony\Component\Validator\Constraints as Assert;

/** What a media reference in a party request body must hold; a null reference passes. */
#[\Attribute(\Attribute::TARGET_PROPERTY | \Attribute::TARGET_METHOD | \Attribute::TARGET_PARAMETER | \Attribute::IS_REPEATABLE)]
final class PartyMediaReferenceRequirements extends Assert\Compound
{
    /** @param array<string, mixed> $options */
    protected function getConstraints(array $options): array
    {
        return [
            new Assert\Collection(fields: [
                'type' => [new Assert\NotNull(), new Assert\Choice(choices: array_column(PartyMediaType::cases(), 'value'))],
                'id' => [new Assert\NotNull(), new Assert\Type('string'), new Assert\Regex(pattern: PublicId::REGEX)],
                'videoId' => new Assert\Optional([new Assert\Type('string'), new Assert\Regex(pattern: PublicId::REGEX)]),
            ]),
        ];
    }
}
