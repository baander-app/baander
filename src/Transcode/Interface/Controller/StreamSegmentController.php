<?php

declare(strict_types=1);

namespace App\Transcode\Interface\Controller;

use App\Shared\Application\Port\PooledDatabaseInterface;
use App\Shared\Domain\Model\PublicId;
use App\Transcode\Application\DTO\MediaTrack;
use App\Transcode\Application\Exception\SubtitleAssetPending;
use App\Shared\Interface\Controller\ApiResponsesTrait;
use App\Shared\Interface\DTO\ApiError;
use App\Transcode\Application\Port\LiveDeliveryAccessPort;
use App\Transcode\Interface\Security\SignedStreamRequest;
use App\Transcode\Application\Port\TranscodeStreamingPortInterface;
use OpenApi\Spec as OA;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\Routing\Attribute\Route;

#[OA\Tag(name: 'Stream', description: 'HLS streaming endpoints')]
#[Route('/api/transcode/{jobPublicId}', name: 'stream_segment_', requirements: [
    'jobPublicId' => PublicId::PATTERN,
    'language' => '(?:s[0-9]+|x[a-f0-9]{32})',
    'segment' => 'full',
])]
final class StreamSegmentController
{
    use ApiResponsesTrait;

    public function __construct(
        private readonly TranscodeStreamingPortInterface $streamingService,
        private readonly SignedStreamRequest $signedRequest,
        private readonly LiveDeliveryAccessPort $ownerAccess,
        private readonly PooledDatabaseInterface $database,
    ) {}

    #[OA\Operation\Get(
        path: '/api/transcode/{jobPublicId}/tracks/{track}/init.mp4',
        summary: 'Get fMP4 track initialization segment',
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
            new OA\Parameter(
                name: 'sig',
                in: 'query',
                description: 'URL signature',
                required: true,
                schema: new OA\Schema(type: 'string'),
            ),
            new OA\Parameter(
                name: 'exp',
                in: 'query',
                description: 'Expiry timestamp',
                required: true,
                schema: new OA\Schema(type: 'integer'),
            ),
        ],
        responses: [
            new OA\Response(
                response: '200',
                description: 'fMP4 init segment',
                content: [
                    new OA\MediaType(
                        mediaType: 'video/mp4',
                        schema: new OA\Schema(type: 'string', format: 'binary'),
                    ),
                    new OA\MediaType(
                        mediaType: 'audio/mp4',
                        schema: new OA\Schema(type: 'string', format: 'binary'),
                    ),
                ],
            ),
            new OA\Response(
                response: '403',
                description: 'Invalid or expired signature',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(
                        type: 'object',
                        properties: [
                            'error' => new OA\Schema(type: 'string'),
                        ],
                        required: ['error'],
                    ),
                ),
            ),
            new OA\Response(
                response: '404',
                description: 'Not found',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(ref: ApiError::class),
                ),
            ),
            new OA\Response(
                response: '409',
                description: 'The job owner may no longer play the video',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(ref: ApiError::class),
                ),
            ),
            new OA\Response(
                response: '503',
                description: 'Init segment is not ready; empty response body',
                headers: [
                    new OA\Header(
                        header: 'Retry-After',
                        schema: new OA\Schema(type: 'integer', example: 2),
                    ),
                ],
                content: [
                    new OA\MediaType(
                        mediaType: 'video/mp4',
                        schema: new OA\Schema(type: 'string', format: 'binary'),
                    ),
                    new OA\MediaType(
                        mediaType: 'audio/mp4',
                        schema: new OA\Schema(type: 'string', format: 'binary'),
                    ),
                ],
            ),
        ],
    )]
    #[Route('/tracks/{track}/init.mp4', name: 'init_segment', requirements: ['track' => 'video|audio'], methods: ['GET'])]
    public function initSegment(string $jobPublicId, MediaTrack $track, Request $request): Response
    {
        if (!$this->signedRequest->isValid($request)) {
            return new JsonResponse(['error' => 'Invalid or expired signature'], Response::HTTP_FORBIDDEN);
        }
        $job = PublicId::fromString($jobPublicId);
        $this->ownerAccess->assertOwnerMayStream($job);

        $generation = $request->query->getInt('generation');
        $resolve = fn(): ?string => $this->streamingService->getInitSegmentPath($job, $track, $generation);
        $path = $resolve();

        if ($path === null) {
            return $this->notFound('Init segment not found.');
        }

        return $this->streamPublished($path, $track, fn(): bool => $resolve() === $path);
    }

    #[OA\Operation\Get(
        path: '/api/transcode/{jobPublicId}/tracks/{track}/segment.m4s',
        summary: 'Get fMP4 media segment (query-param routed)',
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
            new OA\Parameter(
                name: 'index',
                in: 'query',
                description: 'Zero-based generation-local published segment ordinal',
                required: true,
                schema: new OA\Schema(type: 'integer'),
            ),
            new OA\Parameter(
                name: 'sig',
                in: 'query',
                description: 'URL signature',
                required: true,
                schema: new OA\Schema(type: 'string'),
            ),
            new OA\Parameter(
                name: 'exp',
                in: 'query',
                description: 'Expiry timestamp',
                required: true,
                schema: new OA\Schema(type: 'integer'),
            ),
        ],
        responses: [
            new OA\Response(
                response: '200',
                description: 'fMP4 media segment',
                content: [
                    new OA\MediaType(mediaType: 'video/mp4'),
                    new OA\MediaType(mediaType: 'audio/mp4'),
                ],
            ),
            new OA\Response(response: '503', description: 'Published segment is temporarily unavailable'),
            new OA\Response(response: '403', description: 'Invalid or expired signature'),
            new OA\Response(
                response: '404',
                description: 'Not found',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(ref: ApiError::class),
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
    #[Route('/tracks/{track}/segment.m4s', name: 'segment', requirements: ['track' => 'video|audio'], methods: ['GET'])]
    public function segment(string $jobPublicId, MediaTrack $track, Request $request): Response
    {
        if (!$this->signedRequest->isValid($request)) {
            return new JsonResponse(['error' => 'Invalid or expired signature'], Response::HTTP_FORBIDDEN);
        }
        $job = PublicId::fromString($jobPublicId);
        $this->ownerAccess->assertOwnerMayStream($job);

        $index = $request->query->getInt('index', -1);
        if ($index < 0) {
            return new JsonResponse(['error' => 'Missing or invalid index parameter'], Response::HTTP_BAD_REQUEST);
        }

        $generation = $request->query->getInt('generation');
        $resolve = fn(): ?string => $this->streamingService->getSegmentPath($job, $track, $index, $generation);
        $path = $resolve();

        if ($path === null) {
            return $this->notFound('Segment index out of range.');
        }

        return $this->streamPublished($path, $track, fn(): bool => $resolve() === $path);
    }

    // --- Subtitle Segment Delivery ---

    #[OA\Operation\Get(
        path: '/api/transcode/{jobPublicId}/subtitles/{language}/{segment}.vtt',
        summary: 'Get subtitle segment (WebVTT)',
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
            new OA\Parameter(
                name: 'segment',
                in: 'path',
                description: 'Segment name; the whole track is one segment',
                required: true,
                schema: new OA\Schema(type: 'string', enum: ['full']),
            ),
            new OA\Parameter(
                name: 'sig',
                in: 'query',
                description: 'URL signature',
                required: true,
                schema: new OA\Schema(type: 'string'),
            ),
            new OA\Parameter(
                name: 'exp',
                in: 'query',
                description: 'Expiry timestamp',
                required: true,
                schema: new OA\Schema(type: 'integer'),
            ),
        ],
        responses: [
            new OA\Response(
                response: '200',
                description: 'WebVTT subtitle file',
                content: new OA\MediaType(
                    mediaType: 'text/vtt',
                    schema: new OA\Schema(type: 'string'),
                ),
            ),
            new OA\Response(response: '403', description: 'Invalid or expired signature'),
            new OA\Response(response: '404', description: 'Not found'),
            new OA\Response(
                response: '503',
                description: 'Selected subtitle preparation is pending',
                headers: [new OA\Header(header: 'Retry-After', schema: new OA\Schema(type: 'integer', example: 1))],
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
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
    #[Route('/subtitles/{language}/{segment}.vtt', name: 'subtitle_segment', methods: ['GET'])]
    public function subtitleSegment(string $jobPublicId, string $language, string $segment, Request $request): Response
    {
        if (!$this->signedRequest->isValid($request)) {
            return new JsonResponse(['error' => 'Invalid or expired signature'], Response::HTTP_FORBIDDEN);
        }
        $job = PublicId::fromString($jobPublicId);
        $this->ownerAccess->assertOwnerMayStream($job);

        $generation = $request->query->getInt('generation');
        $resolve = fn(): ?string => $this->streamingService->getSubtitleSegmentPath($job, $language, $segment, $generation, $request->query->getString('revision') ?: null);
        try {
            $path = $resolve();
        } catch (SubtitleAssetPending) {
            return new JsonResponse(
                new ApiError('Subtitle preparation is in progress.', 503, ['reason' => 'subtitle_preparation_pending'])->toArray(),
                Response::HTTP_SERVICE_UNAVAILABLE,
                ['Cache-Control' => 'no-store', 'Retry-After' => '1'],
            );
        }

        if ($path === null) {
            return $this->notFound('Subtitle segment not found.');
        }

        $valid = static function () use ($resolve, $path): bool {
            try {
                return $resolve() === $path;
            } catch (SubtitleAssetPending) {
                return false;
            }
        };
        return $this->streamFile($path, 'text/vtt', $valid);
    }

    /**
     * Streams a file of the published index. FFmpeg's DASH muxer closes a segment before it renames
     * the index that lists it into place, and the index's reader has checked the file's boxes, so
     * the file is complete.
     *
     * @param callable(): bool $valid whether the index still resolves to the file
     */
    private function streamPublished(string $path, MediaTrack $track, callable $valid): Response
    {
        $contentType = $track === MediaTrack::Video ? 'video/mp4' : 'audio/mp4';
        clearstatcache(true, $path);
        if (!is_file($path)) {
            return new StreamedResponse(
                static fn() => print '',
                Response::HTTP_SERVICE_UNAVAILABLE,
                ['Content-Type' => $contentType, 'Retry-After' => '2'],
            );
        }

        return $this->streamFile($path, $contentType, $valid);
    }

    /**
     * Stream a file without loading its complete contents into PHP memory.
     * Refresh metadata before constructing Content-Length. The file can still
     * change before the callback opens it; the already-sent status cannot be
     * changed if the file disappears at that point.
     */
    private function streamFile(string $path, string $contentType, ?callable $valid = null): Response
    {
        if ($valid !== null && !$valid()) {
            return new JsonResponse(['error' => 'Media generation is unavailable'], Response::HTTP_SERVICE_UNAVAILABLE);
        }
        clearstatcache(true, $path);
        if (!is_file($path)) {
            return new JsonResponse(['error' => 'Segment file not found'], Response::HTTP_NOT_FOUND);
        }

        $size = filesize($path);
        if ($size === false || $size <= 0) {
            return new JsonResponse(['error' => 'Segment file empty'], Response::HTTP_SERVICE_UNAVAILABLE);
        }

        return new StreamedResponse(
            function () use ($path, $valid): void {
                if ($valid !== null && !$valid()) {
                    return;
                }
                // The check has borrowed a connection, and a slow client takes long for the file.
                $this->database->release();
                $stream = @fopen($path, 'rb');
                if ($stream === false) {
                    // File vanished between the stat and the open (race).
                    // The response status was already sent as 200; emit an
                    // empty body rather than crashing on fpassthru(false).
                    return;
                }
                fpassthru($stream);
                fclose($stream);
            },
            200,
            [
                'Content-Type' => $contentType,
                'Content-Length' => (string) $size,
                'Cache-Control' => 'no-store',
            ],
        );
    }
}
