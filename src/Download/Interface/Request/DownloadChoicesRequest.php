<?php

declare(strict_types=1);

namespace App\Download\Interface\Request;

use App\Shared\Domain\Model\PublicId;
use OpenApi\Spec as OA;
use Symfony\Component\DependencyInjection\Attribute\Exclude;
use Symfony\Component\Validator\Constraints as Assert;

#[Exclude]
#[OA\Schema(
    type: 'object',
    properties: [
        'video' => new OA\Schema(
            description: 'Public ID of the video to download: a movie version, an episode or a disc title',
            type: 'string',
            minLength: PublicId::LENGTH,
            maxLength: PublicId::LENGTH,
            pattern: PublicId::SCHEMA_PATTERN,
        ),
        'device' => new OA\Schema(ref: DownloadDeviceCapabilities::class),
    ],
    required: ['video', 'device'],
    component: 'DownloadChoicesRequest',
)]
final readonly class DownloadChoicesRequest
{
    public function __construct(
        #[Assert\Length(exactly: PublicId::LENGTH)]
        #[Assert\Regex(pattern: PublicId::REGEX)]
        public string $video,
        #[Assert\Valid]
        public DownloadDeviceCapabilities $device,
    ) {
    }
}
