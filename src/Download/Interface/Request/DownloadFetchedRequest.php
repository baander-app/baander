<?php

declare(strict_types=1);

namespace App\Download\Interface\Request;

use OpenApi\Spec as OA;
use Symfony\Component\DependencyInjection\Attribute\Exclude;
use Symfony\Component\Validator\Constraints as Assert;

#[Exclude]
#[OA\Schema(
    type: 'object',
    properties: [
        'sha256' => new OA\Schema(
            description: 'The SHA-256 of the file the device holds, in hex',
            type: 'string',
            maxLength: 64,
            minLength: 64,
            pattern: '^[0-9a-fA-F]{64}$',
        ),
    ],
    required: ['sha256'],
    component: 'DownloadFetchedRequest',
)]
final readonly class DownloadFetchedRequest
{
    public function __construct(
        #[Assert\Regex(pattern: '/\A[0-9a-fA-F]{64}\z/D')]
        public string $sha256,
    ) {
    }
}
