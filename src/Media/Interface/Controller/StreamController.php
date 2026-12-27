<?php

declare(strict_types=1);

namespace App\Media\Interface\Controller;

use App\Media\Application\Port\MediaReadScopeProviderInterface;
use App\Media\Application\Port\PlaybackMediaAccessInterface;
use App\Media\Application\Port\PlaybackMediaUnavailable;
use App\Media\Application\Port\StreamPortInterface;
use App\Shared\Application\Port\SystemSettingsPortInterface;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Interface\Controller\ApiResponsesTrait;
use App\Shared\Interface\Controller\TranslatorTrait;
use App\Shared\Interface\DTO\ApiError;
use App\Shared\Interface\Http\LibraryFileResponse;
use App\Transcode\Application\DTO\MediaOperation;
use App\Transcode\Application\Exception\AudioRenditionBusyException;
use App\Transcode\Application\Exception\AudioRenditionFailedException;
use App\Transcode\Application\Exception\MediaEncodingProhibitedException;
use App\Transcode\Application\Port\AudioRendition;
use App\Transcode\Application\Port\AudioRenditionFormat;
use App\Transcode\Application\Port\AudioRenditionPortInterface;
use App\Transcode\Application\Port\MediaExecutionPolicyInterface;
use App\Transcode\Application\Settings\TranscodeSettingDefinitions;
use OpenApi\Spec as OA;
use SwooleBundle\SwooleBundle\Bridge\Symfony\HttpFoundation\SwooleBinaryFileResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\Routing\Attribute\Route;

#[OA\Tag(name: 'Media', description: 'Media file and streaming endpoints')]
#[Route('/api/stream', name: 'stream_')]
final class StreamController
{
    use ApiResponsesTrait;
    use TranslatorTrait;

    public function __construct(
        private readonly MediaExecutionPolicyInterface $executionPolicy,
        private readonly StreamPortInterface $streamService,
        private readonly MediaReadScopeProviderInterface $scopes,
        private readonly AudioRenditionPortInterface $renditions,
        private readonly SystemSettingsPortInterface $settings,
        private readonly PlaybackMediaAccessInterface $access,
    ) {
    }

    /**
     * Stream a track by its PublicId with HTTP Range (206) support.
     *
     * With `format` (and optionally `bitrate`) the track is transcoded. A cached
     * rendition streams with Range support; otherwise the response streams the
     * encode while it runs, without byte ranges.
     */
    #[OA\Operation\Get(
        path: '/api/stream/track',
        summary: 'Stream a track by PublicId with HTTP Range support',
        description: 'With `format` (and optionally `bitrate`) the track is transcoded. A cached' . "\n" . 'rendition streams with Range support; otherwise the response streams the' . "\n" . 'encode while it runs, without byte ranges.',
        parameters: [
            new OA\Parameter(
                name: 'id',
                in: 'query',
                description: 'PublicId of the track',
                required: true,
                schema: new OA\Schema(type: 'string'),
            ),
            new OA\Parameter(
                name: 'format',
                in: 'query',
                description: 'Transcode to this audio format. Without it the original file is streamed.',
                required: false,
                schema: new OA\Schema(
                    type: 'string',
                    enum: ['opus', 'aac', 'mp3'],
                ),
            ),
            new OA\Parameter(
                name: 'bitrate',
                in: 'query',
                description: 'Target bitrate in bits per second; requires format. Capped at the server\'s transcode.max_bitrate (which also applies when no bitrate is given), then snapped down to the nearest of 64000, 96000, 128000, 160000, 192000, 256000 and 320000 that the format supports (opus at most 256000). A value below 64000 gets 64000.',
                required: false,
                schema: new OA\Schema(type: 'integer', minimum: 1),
            ),
            new OA\Parameter(
                name: 'party',
                in: 'query',
                description: 'Public ID of the party this playback follows. Once the caller\'s own libraries refuse the track, the party admits it while the caller is a live member of it and the track is its current item or waits in its queue.',
                required: false,
                schema: new OA\Schema(type: 'string', pattern: PublicId::SCHEMA_PATTERN),
            ),
        ],
        responses: [
            new OA\Response(
                response: '200',
                description: 'Full file (audio/video stream). A transcode that is still encoding streams progressively with Accept-Ranges: none.',
            ),
            new OA\Response(response: '206', description: 'Partial content (single byte range request)'),
            new OA\Response(
                response: '400',
                description: 'Unsupported format or invalid bitrate',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(ref: ApiError::class),
                ),
            ),
            new OA\Response(
                response: '403',
                description: 'No access to the track, or a format was requested while transcode.enabled is off',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(ref: ApiError::class),
                ),
            ),
            new OA\Response(response: '416', description: 'Requested byte range is not satisfiable'),
            new OA\Response(
                response: '404',
                description: 'Track not found',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(ref: ApiError::class),
                ),
            ),
            new OA\Response(
                response: '409',
                description: 'The track cannot be served; `error.details.reason` names why: `media_unavailable` when the track file or a symlink on its path leads outside its library, `source_stream_metadata_unavailable` or `copy_failed` when the selected audio cannot be copied, `encoding_prohibited` when the deployment runs no slots for the encoding or stream copy',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(ref: ApiError::class),
                ),
            ),
            new OA\Response(
                response: '500',
                description: 'Transcoding failed',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(ref: ApiError::class),
                ),
            ),
            new OA\Response(
                response: '503',
                description: 'Every audio slot stayed busy for the whole start wait, so the rendition or stream copy has not started yet. The work stays queued; retry after the Retry-After delay to follow it. The error details carry reason audio_slots_busy.',
                headers: [
                    new OA\Header(
                        header: 'Retry-After',
                        description: 'Seconds to wait before retrying',
                        schema: new OA\Schema(type: 'integer', example: AudioRenditionBusyException::RETRY_AFTER_SECONDS),
                    ),
                ],
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(ref: ApiError::class),
                ),
            ),
        ],
    )]
    #[Route('/track', name: 'track', methods: ['GET'])]
    public function streamById(Request $request): Response
    {
        $id = $request->query->get('id');

        if ($id === null || trim((string) $id) === '') {
            return $this->notFound($this->trans('errors.missing_track_id', domain: 'media'));
        }

        try {
            $trackId = PublicId::fromString((string) $id);
        } catch (\InvalidArgumentException) {
            return $this->notFound($this->trans('errors.invalid_track_id_format', domain: 'media'));
        }

        $scope = $this->scopes->current();

        if ($scope->getActorId() === null) {
            return $this->unauthorized($this->trans('errors.authentication_required', domain: 'media'));
        }

        $libraryId = $this->streamService->getLibraryIdForTrack($trackId);
        if ($libraryId === null) {
            return $this->notFound($this->trans('errors.track_not_found', domain: 'media'));
        }

        if (!$scope->getLibraries()->allows($libraryId) && !$this->partyGrants($request, $scope->getActorId(), $trackId)) {
            return $this->forbidden($this->trans('errors.forbidden.default', domain: 'messages'));
        }

        try {
            $metadata = $this->streamService->getTrackMetadata($trackId);
            $fullPath = $this->streamService->resolveTrackPath($trackId);
        } catch (\InvalidArgumentException) {
            return $this->notFound($this->trans('errors.track_not_found', domain: 'media'));
        }

        if (!file_exists($fullPath)) {
            return $this->notFound($this->trans('errors.file_not_found', domain: 'media'));
        }

        $mode = $request->query->getString('mode');
        if (!in_array($mode, ['', 'copy'], true)) {
            return $this->errorResponse('Invalid audio presentation mode.');
        }
        $copy = $mode === 'copy';
        $format = (string) $request->query->get('format', '');
        $bitrate = (string) $request->query->get('bitrate', '');
        if ($format === '' && !$copy) {
            if ($bitrate !== '') {
                return $this->errorResponse($this->trans('errors.invalid_transcode_bitrate', domain: 'media'));
            }

            $original = LibraryFileResponse::open($fullPath);

            return $original === null
                ? $this->notFound($this->trans('errors.file_not_found', domain: 'media'))
                : self::attachment($original, $metadata->mimeType);
        }

        $renditionFormat = AudioRenditionFormat::tryFrom(strtolower($format));
        if ($renditionFormat === null) {
            return $this->errorResponse($this->trans('errors.unsupported_transcode_format', domain: 'media'));
        }
        if ($bitrate !== '' && (!ctype_digit($bitrate) || (int) $bitrate === 0)) {
            return $this->errorResponse($this->trans('errors.invalid_transcode_bitrate', domain: 'media'));
        }
        if ($copy) {
            $index = $request->query->getString('index');
            if ($format !== 'aac' || $request->query->getString('container') !== 'mp4' || $bitrate !== ''
                || !ctype_digit($index) || $metadata->streamIndex !== (int) $index
                || $metadata->codec !== 'aac' || $metadata->sourceHash === null) {
                return $this->errorResponse('The selected audio cannot be copied.', Response::HTTP_CONFLICT, ['reason' => 'source_stream_metadata_unavailable']);
            }
        }
        if (!$copy && $this->executionPolicy->permits(MediaOperation::AudioEncode) && $this->settings->get(TranscodeSettingDefinitions::ENABLED) !== true) {
            return $this->errorResponse($this->trans('errors.transcode_disabled', domain: 'media'), Response::HTTP_FORBIDDEN);
        }
        // transcode.max_bitrate is in kilobits; without a requested bitrate the cap applies.
        $maxBitrate = (int) $this->settings->get(TranscodeSettingDefinitions::MAX_BITRATE) * 1000;
        $targetBitrate = $bitrate === '' ? $maxBitrate : min((int) $bitrate, $maxBitrate);

        try {
            $rendition = $copy
                ? ($this->renditions->findCompleteCopy($trackId->toString(), $fullPath, (string) $metadata->sourceHash, (int) $metadata->streamIndex)
                    ?? $this->renditions->openCopy($trackId->toString(), $fullPath, (string) $metadata->sourceHash, (int) $metadata->streamIndex))
                : $this->renditions->open($trackId->toString(), $fullPath, $renditionFormat, $targetBitrate);
        } catch (MediaEncodingProhibitedException $error) {
            return $this->errorResponse($error->getMessage(), Response::HTTP_CONFLICT, $error->details);
        } catch (AudioRenditionBusyException) {
            $response = $this->errorResponse(
                $this->trans('errors.transcode_busy', domain: 'media'),
                Response::HTTP_SERVICE_UNAVAILABLE,
                ['reason' => 'audio_slots_busy'],
            );
            $response->headers->set('Retry-After', (string) AudioRenditionBusyException::RETRY_AFTER_SECONDS);

            return $response;
        } catch (AudioRenditionFailedException) {
            return $this->errorResponse(
                $this->trans('errors.transcode_failed', domain: 'media'),
                $copy ? Response::HTTP_CONFLICT : Response::HTTP_INTERNAL_SERVER_ERROR,
                $copy ? ['reason' => 'copy_failed'] : [],
            );
        }

        return $rendition->isComplete()
            ? self::attachment(new SwooleBinaryFileResponse((string) $rendition->path), $rendition->mimeType())
            : $this->progressiveResponse($rendition);
    }

    /** Whether the party the request names admits the track that the caller's own libraries refuse. */
    private function partyGrants(Request $request, Uuid $actor, PublicId $trackId): bool
    {
        $party = $request->query->all()['party'] ?? null;
        if (!is_string($party)) {
            return false;
        }
        try {
            $this->access->assertTrackAccess($actor, $trackId, PublicId::fromString($party));
        } catch (\InvalidArgumentException|PlaybackMediaUnavailable) {
            return false;
        }

        return true;
    }

    private static function attachment(SwooleBinaryFileResponse $response, string $mimeType): Response
    {
        $response->headers->set('Content-Type', $mimeType);
        // Every request must recheck library access, including byte-range retries.
        $response->headers->set('Cache-Control', 'private, no-store');
        // Both act only on navigation; media elements, MSE and fetch read the body as before. The
        // disposition names no file because Symfony refuses a non-ASCII or `%` fallback name.
        $response->headers->set('Content-Disposition', ResponseHeaderBag::DISPOSITION_ATTACHMENT);
        $response->headers->set('Content-Security-Policy', "default-src 'none'; sandbox");

        return $response;
    }

    private function progressiveResponse(AudioRendition $rendition): Response
    {
        return new StreamedResponse(
            static function () use ($rendition): void {
                foreach ($rendition->chunks() as $chunk) {
                    echo $chunk;
                    flush();
                }
            },
            Response::HTTP_OK,
            [
                'Content-Type' => $rendition->format->mimeType(),
                // The rendition is still being written, so its length is unknown.
                'Accept-Ranges' => 'none',
                'Cache-Control' => 'private, no-store',
            ],
        );
    }
}
