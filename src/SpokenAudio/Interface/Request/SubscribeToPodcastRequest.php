<?php

declare(strict_types=1);

namespace App\SpokenAudio\Interface\Request;

use App\Shared\Domain\Model\PublicId;
use OpenApi\Spec as OA;
use Symfony\Component\Validator\Constraints as Assert;

#[OA\Schema(
    type: 'object',
    properties: [
        'address' => new OA\Schema(type: 'string', maxLength: 2048, description: 'Of the feed, or of a page that names it'),
        'library' => new OA\Schema(type: 'string', pattern: PublicId::SCHEMA_PATTERN, description: 'Public ID of a library that the server keeps itself'),
    ],
    required: ['address', 'library'],
    component: 'SubscribeToPodcastRequest',
)]
final readonly class SubscribeToPodcastRequest
{
    public function __construct(
        #[\SensitiveParameter]
        #[Assert\Length(max: 2048)]
        public string $address,
        #[Assert\Regex(PublicId::REGEX)]
        public string $library,
    ) {}
}
