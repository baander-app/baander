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
        'requestId' => new OA\Schema(
            description: 'The client\'s UUID for this request. A repeat with the same ID answers the download the first request created, so a client retries a request whose answer it lost without starting a second download.',
            type: 'string',
            format: 'uuid',
        ),
        'video' => new OA\Schema(
            description: 'Public ID of the video to download: a movie version, an episode or a disc title',
            type: 'string',
            minLength: PublicId::LENGTH,
            maxLength: PublicId::LENGTH,
            pattern: PublicId::SCHEMA_PATTERN,
        ),
        'deviceId' => new OA\Schema(
            description: 'Public ID of the member\'s registered device the download is for',
            type: 'string',
            minLength: PublicId::LENGTH,
            maxLength: PublicId::LENGTH,
            pattern: PublicId::SCHEMA_PATTERN,
        ),
        'device' => new OA\Schema(ref: DownloadDeviceCapabilities::class),
        'selection' => new OA\Schema(ref: DownloadSelectionRequest::class),
    ],
    required: ['requestId', 'video', 'deviceId', 'device', 'selection'],
    component: 'DownloadCreateRequest',
)]
final readonly class DownloadCreateRequest
{
    public function __construct(
        #[Assert\Uuid]
        public string $requestId,
        #[Assert\Length(exactly: PublicId::LENGTH)]
        #[Assert\Regex(pattern: PublicId::REGEX)]
        public string $video,
        #[Assert\Length(exactly: PublicId::LENGTH)]
        #[Assert\Regex(pattern: PublicId::REGEX)]
        public string $deviceId,
        #[Assert\Valid]
        public DownloadDeviceCapabilities $device,
        #[Assert\Valid]
        public DownloadSelectionRequest $selection,
    ) {
    }
}
