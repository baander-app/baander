<?php

declare(strict_types=1);

namespace App\Transcode\Interface\Controller;

use App\Shared\Application\Port\SleeperInterface;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Interface\Controller\ApiResponsesTrait;
use App\Shared\Interface\DTO\ApiError;
use App\Transcode\Application\DTO\MediaTrack;
use App\Transcode\Application\DTO\TranscodeRenditionSet;
use App\Transcode\Application\Port\LiveDeliveryAccessPort;
use App\Transcode\Application\Port\PlaybackPortInterface;
use App\Transcode\Application\Port\TranscodePublicViewInterface;
use App\Transcode\Application\Port\TranscodeStreamingPortInterface;
use App\Transcode\Interface\Security\SignedStreamRequest;
use OpenApi\Spec as OA;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

#[OA\Tag(name: 'Streaming', description: 'HLS/DASH streaming endpoints')]
#[Route('/api/transcode', name: 'stream_', requirements: [
    'videoId' => PublicId::PATTERN,
    'jobPublicId' => PublicId::PATTERN,
    'language' => '(?:s[0-9]+|x[a-f0-9]{32})',
])]
final class StreamManifestController
{
    use ApiResponsesTrait;

    public function __construct(
        private readonly TranscodeStreamingPortInterface $streamingService,
        private readonly SignedStreamRequest $signedRequest,
        private readonly PlaybackPortInterface $playback,
        private readonly TranscodePublicViewInterface $publicView,
        private readonly SleeperInterface $sleeper,
        private readonly LiveDeliveryAccessPort $ownerAccess,
    ) {
    }

    #[OA\Operation\Get(
        path: '/api/transcode/{videoId}/master.m3u8',
        summary: 'Get HLS master playlist',
        parameters: [
            new OA\Parameter(
                name: 'set',
                in: 'query',
                description: 'Canonical signed set of admitted job and generation pairs',
                required: true,
                schema: new OA\Schema(type: 'string'),
            ),
            new OA\Parameter(
                name: 'videoId',
                in: 'path',
                description: 'Video public identifier',
                required: true,
                schema: new OA\Schema(
                    type: 'string',
                    minLength: PublicId::LENGTH,
                    maxLength: PublicId::LENGTH,
                    pattern: PublicId::SCHEMA_PATTERN,
                ),
            ),
        ],
        responses: [
            new OA\Response(
                response: '200',
                description: 'HLS master manifest',
                content: new OA\MediaType(mediaType: 'application/vnd.apple.mpegurl'),
            ),
            new OA\Response(
                response: '409',
                description: 'The job owner may no longer play the video',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(ref: ApiError::class),
                ),
            ),
        ],
    )]
    #[Route('/{videoId}/master.m3u8', name: 'master_manifest', methods: ['GET'])]
    public function masterManifest(string $videoId, Request $request): StreamedResponse
    {
        $expiresAt = $this->signedRequest->validate($request);
        $videoUuid = $this->requireVideo($videoId);
        $renditions = $this->renditionSet($request);
        $this->ownerAccess->assertOwnersMayStream($this->jobIds($renditions));

        $manifest = $this->streamingService->getMasterManifest($videoUuid, $renditions, $expiresAt);

        return new StreamedResponse(static fn() => print $manifest, $this->available($manifest) ? 200 : 503, [
            'Cache-Control' => 'no-store',
            'Retry-After' => '2',
            'Content-Type' => 'application/vnd.apple.mpegurl',
        ]);
    }

    #[OA\Operation\Get(
        path: '/api/transcode/{jobPublicId}/tracks/{track}/media.m3u8',
        summary: 'Get HLS media playlist for a specific rendition',
        parameters: [
            new OA\Parameter(
                name: 'track',
                in: 'path',
                description: 'Published media component',
                required: true,
                schema: new OA\Schema(
                    type: 'string',
                    enum: ['video', 'audio'],
                ),
            ),
            new OA\Parameter(
                name: 'generation',
                in: 'query',
                description: 'Pinned media execution generation',
                required: true,
                schema: new OA\Schema(type: 'integer', minimum: 1),
            ),
            new OA\Parameter(
                name: 'jobPublicId',
                in: 'path',
                description: 'Job public ID',
                required: true,
                schema: new OA\Schema(
                    type: 'string',
                    minLength: PublicId::LENGTH,
                    maxLength: PublicId::LENGTH,
                    pattern: PublicId::SCHEMA_PATTERN,
                ),
            ),
        ],
        responses: [
            new OA\Response(
                response: '200',
                description: 'HLS media manifest',
                content: new OA\MediaType(mediaType: 'application/vnd.apple.mpegurl'),
            ),
            new OA\Response(
                response: '409',
                description: 'The job owner may no longer play the video',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(ref: ApiError::class),
                ),
            ),
        ],
    )]
    #[Route('/{jobPublicId}/tracks/{track}/media.m3u8', name: 'media_manifest', requirements: ['track' => 'video|audio'], methods: ['GET'])]
    public function mediaManifest(string $jobPublicId, MediaTrack $track, Request $request): StreamedResponse
    {
        $expiresAt = $this->signedRequest->validate($request);
        $publicId = PublicId::fromString($jobPublicId);
        $this->ownerAccess->assertOwnerMayStream($publicId);

        $manifest = $this->streamingService->getMediaManifest($publicId, $track, $request->query->getInt('generation'), $expiresAt);

        return new StreamedResponse(static fn() => print $manifest, $this->available($manifest) ? 200 : 503, [
            'Cache-Control' => 'no-store',
            'Retry-After' => '2',
            'Content-Type' => 'application/vnd.apple.mpegurl',
        ]);
    }

    #[OA\Operation\Get(
        path: '/api/transcode/{videoId}/manifest.mpd',
        summary: 'Get DASH manifest for a video',
        parameters: [
            new OA\Parameter(
                name: 'set',
                in: 'query',
                description: 'Canonical signed set of admitted job and generation pairs',
                required: true,
                schema: new OA\Schema(type: 'string'),
            ),
            new OA\Parameter(
                name: 'videoId',
                in: 'path',
                description: 'Video public identifier',
                required: true,
                schema: new OA\Schema(
                    type: 'string',
                    minLength: PublicId::LENGTH,
                    maxLength: PublicId::LENGTH,
                    pattern: PublicId::SCHEMA_PATTERN,
                ),
            ),
        ],
        responses: [
            new OA\Response(
                response: '200',
                description: 'DASH manifest',
                content: new OA\MediaType(mediaType: 'application/dash+xml'),
            ),
            new OA\Response(
                response: '409',
                description: 'The job owner may no longer play the video',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(ref: ApiError::class),
                ),
            ),
        ],
    )]
    #[Route('/{videoId}/manifest.mpd', name: 'dash_manifest', methods: ['GET'])]
    public function dashManifest(string $videoId, Request $request): StreamedResponse
    {
        $expiresAt = $this->signedRequest->validate($request);
        $video = $this->requireVideo($videoId);
        $renditions = $this->renditionSet($request);
        $this->ownerAccess->assertOwnersMayStream($this->jobIds($renditions));
        $manifest = $this->streamingService->getDashManifest($video, $renditions, $expiresAt);
        if (str_contains($manifest, 'type="dynamic"')) {
            // Some readers ignore the update interval when a growing SegmentList is exhausted.
            $this->sleeper->sleep(1.0);
            $this->signedRequest->validate($request);
            $manifest = $this->streamingService->getDashManifest($video, $renditions, $expiresAt);
        }
        return new StreamedResponse(static fn() => print $manifest, $this->available($manifest) ? 200 : 503, [
            'Cache-Control' => 'no-store', 'Retry-After' => '2', 'Content-Type' => 'application/dash+xml',
        ]);
    }

    #[OA\Operation\Get(
        path: '/api/transcode/{videoId}/quality-ladder',
        summary: 'Get available quality tiers for a video',
        parameters: [
            new OA\Parameter(
                name: 'requestId',
                in: 'query',
                description: 'Playback client session identifier',
                required: true,
                schema: new OA\Schema(type: 'string', format: 'uuid'),
            ),
            new OA\Parameter(
                name: 'jobIds',
                in: 'query',
                description: 'Exact admitted jobs',
                required: true,
                schema: new OA\Schema(
                    type: 'array',
                    items: new OA\Schema(type: 'string'),
                    minItems: 1,
                    maxItems: 3,
                ),
            ),
            new OA\Parameter(
                name: 'videoId',
                in: 'path',
                description: 'Video public identifier',
                required: true,
                schema: new OA\Schema(
                    type: 'string',
                    minLength: PublicId::LENGTH,
                    maxLength: PublicId::LENGTH,
                    pattern: PublicId::SCHEMA_PATTERN,
                ),
            ),
        ],
        responses: [
            new OA\Response(
                response: '200',
                description: 'Available quality tiers',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(
                        type: 'object',
                        properties: [
                            'data' => new OA\Schema(
                                type: 'array',
                                items: new OA\Schema(
                                    type: 'object',
                                    properties: [
                                        'quality' => new OA\Schema(type: 'string'),
                                        'width' => new OA\Schema(type: 'integer'),
                                        'height' => new OA\Schema(type: 'integer'),
                                    ],
                                ),
                            ),
                        ],
                    ),
                ),
            ),
        ],
    )]
    #[Route('/{videoId}/quality-ladder', name: 'quality_ladder', methods: ['GET'])]
    public function qualityLadder(string $videoId, Request $request): JsonResponse
    {
        try {
            $requestId = Uuid::fromString($request->query->getString('requestId'))->toString();
            $identifiers = $request->query->all('jobIds');
            if ($identifiers === [] || !array_is_list($identifiers) || count($identifiers) > 3) {
                throw new \InvalidArgumentException('One to three admitted job identifiers are required.');
            }
            $jobIds = array_map(static function (mixed $id): PublicId {
                if (!is_string($id)) {
                    throw new \InvalidArgumentException('Job identifiers must be strings.');
                }
                return PublicId::fromString($id);
            }, $identifiers);
        } catch (\InvalidArgumentException $error) {
            throw new BadRequestHttpException('A playback client session UUID and admitted job identifiers are required.', $error);
        }
        $video = $this->requireVideo($videoId);
        $this->playback->assertAccess($video);
        $jobs = $this->playback->findSessions($video, $requestId, $jobIds) |> array_keys(...);
        $tiers = $this->streamingService->getQualityLadderForVideo($video, $jobs);

        return $this->successResponse($tiers);
    }

    #[OA\Operation\Get(
        path: '/api/transcode/{jobPublicId}/subtitles/{language}/media.m3u8',
        summary: 'Get HLS subtitle playlist for a source track',
        parameters: [
            new OA\Parameter(
                name: 'generation',
                in: 'query',
                description: 'Pinned media execution generation',
                required: true,
                schema: new OA\Schema(type: 'integer', minimum: 1),
            ),
            new OA\Parameter(
                name: 'jobPublicId',
                in: 'path',
                description: 'Job public ID',
                required: true,
                schema: new OA\Schema(
                    type: 'string',
                    minLength: PublicId::LENGTH,
                    maxLength: PublicId::LENGTH,
                    pattern: PublicId::SCHEMA_PATTERN,
                ),
            ),
            new OA\Parameter(
                name: 'language',
                in: 'path',
                description: 'Source subtitle track key: s followed by the absolute FFprobe stream index (for example s2), or x followed by 32 hexadecimal characters for a sidecar file',
                required: true,
                schema: new OA\Schema(type: 'string', pattern: '^(?:s[0-9]+|x[a-f0-9]{32})$'),
            ),
        ],
        responses: [
            new OA\Response(
                response: '200',
                description: 'HLS subtitle manifest',
                content: new OA\MediaType(
                    mediaType: 'application/vnd.apple.mpegurl',
                    schema: new OA\Schema(type: 'string'),
                ),
            ),
            new OA\Response(
                response: '409',
                description: 'The job owner may no longer play the video',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(ref: ApiError::class),
                ),
            ),
        ],
    )]
    #[Route('/{jobPublicId}/subtitles/{language}/media.m3u8', name: 'subtitle_manifest', methods: ['GET'])]
    public function subtitleManifest(string $jobPublicId, string $language, Request $request): StreamedResponse
    {
        $expiresAt = $this->signedRequest->validate($request);
        $publicId = PublicId::fromString($jobPublicId);
        $this->ownerAccess->assertOwnerMayStream($publicId);
        $manifest = $this->streamingService->getSubtitleManifest($publicId, $language, $request->query->getInt('generation'), $expiresAt, $request->query->getString('revision') ?: null);

        return new StreamedResponse(static fn() => print $manifest, $this->available($manifest) ? 200 : 503, [
            'Cache-Control' => 'no-store',
            'Retry-After' => '2',
            'Content-Type' => 'application/vnd.apple.mpegurl',
        ]);
    }

    /** @return list<array{jobId: string, generation: int}> */
    private function renditionSet(Request $request): array
    {
        $encoded = $request->query->get('set');
        if (!is_string($encoded)) {
            throw new BadRequestHttpException('A signed rendition set is required.');
        }
        try {
            return TranscodeRenditionSet::parse($encoded);
        } catch (\InvalidArgumentException) {
            throw new BadRequestHttpException('Invalid signed rendition set.');
        }
    }

    /**
     * @param list<array{jobId: string, generation: int}> $renditions
     * @return list<PublicId>
     */
    private function jobIds(array $renditions): array
    {
        return array_map(PublicId::fromString(...), array_column($renditions, 'jobId'));
    }

    private function available(string $manifest): bool
    {
        return str_contains($manifest, '#EXTINF:') || str_contains($manifest, '#EXT-X-STREAM-INF:') || str_contains($manifest, '<Representation');
    }

    private function requireVideo(string $publicId): Uuid
    {
        try {
            $video = $this->publicView->videoId(PublicId::fromString($publicId));
        } catch (\InvalidArgumentException) {
            throw new NotFoundHttpException('Video not found.');
        }

        return $video ?? throw new NotFoundHttpException('Video not found.');
    }
}
