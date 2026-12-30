<?php

declare(strict_types=1);

namespace App\Media\Interface\Controller;

use App\Catalog\Application\Port\VideoPortInterface;
use App\Media\Application\Port\MediaReadScopeProviderInterface;
use App\Media\Application\Port\PlaybackMediaAccessInterface;
use App\Media\Application\Port\PlaybackMediaUnavailable;
use App\Media\Application\Port\SpokenSourcePortInterface;
use App\Media\Application\Port\StreamPortInterface;
use App\Media\Application\Service\SpokenConversion;
use App\Media\Application\Service\SpokenDelivery;
use App\Media\Interface\Http\ProgressiveAudioResponse;
use App\Shared\Application\Exception\ConflictException;
use App\Shared\Application\Port\SystemSettingsPortInterface;
use App\Transcode\Application\DTO\MediaOperation;
use App\Transcode\Application\Exception\AudioRenditionBusyException;
use App\Transcode\Application\Exception\AudioRenditionFailedException;
use App\Transcode\Application\Port\MediaExecutionPolicyInterface;
use App\Transcode\Application\Settings\TranscodeSettingDefinitions;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use App\Shared\Interface\Controller\ApiResponsesTrait;
use App\Shared\Interface\DTO\ApiError;
use App\Shared\Interface\Http\LibraryFileResponse;
use App\Transcode\Application\Port\AudioRendition;
use App\Transcode\Application\Port\AudioRenditionFormat;
use App\Transcode\Application\Port\AudioRenditionPortInterface;
use App\Transcode\Application\Port\StreamAuthPortInterface;
use OpenApi\Spec as OA;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\Routing\Attribute\Route;
use SwooleBundle\SwooleBundle\Bridge\Symfony\HttpFoundation\SwooleBinaryFileResponse;

#[OA\Tag(name: 'Media', description: 'Media file and streaming endpoints')]
final readonly class OriginalMediaController
{
    use ApiResponsesTrait;

    public function __construct(
        private MediaExecutionPolicyInterface $executionPolicy,
        private SystemSettingsPortInterface $settings,
        private MediaReadScopeProviderInterface $scopes,
        private PlaybackMediaAccessInterface $access,
        private VideoPortInterface $videos,
        private StreamPortInterface $tracks,
        private AudioRenditionPortInterface $renditions,
        private StreamAuthPortInterface $signatures,
        private SpokenSourcePortInterface $spokenSources,
        private SpokenConversion $conversions,
    ) {
    }

    #[OA\Operation\Get(
        path: '/api/stream/video',
        summary: 'Deliver an authorized original video with byte ranges',
    )]
    #[OA\Operation\Head(
        path: '/api/stream/video',
        summary: 'Return the original video response headers without a body',
    )]
    #[OA\Parameter(
        name: 'id',
        in: 'query',
        required: true,
        schema: new OA\Schema(type: 'string'),
        fan: OA\Fan::All,
    )]
    #[OA\Parameter(
        name: 'party',
        in: 'query',
        required: false,
        description: 'Public ID of the party this playback follows; a signed URL carries it inside its signature. Once the owner\'s own libraries refuse the media, the party admits it while the owner is a live member of it and the media is its current item or waits in its queue.',
        schema: new OA\Schema(type: 'string', pattern: PublicId::SCHEMA_PATTERN),
        fan: OA\Fan::All,
    )]
    #[OA\Response(
        response: 200,
        description: 'Original video',
        fan: OA\Fan::All,
    )]
    #[OA\Response(
        response: 206,
        description: 'Byte range',
        fan: OA\Fan::All,
    )]
    #[OA\Response(
        response: 403,
        description: 'Media access denied',
        content: new OA\MediaType\Json(
            schema: new OA\Schema(ref: ApiError::class),
        ),
        fan: OA\Fan::All,
    )]
    #[OA\Response(
        response: 404,
        description: 'Playback media is unavailable',
        content: new OA\MediaType\Json(
            schema: new OA\Schema(ref: ApiError::class),
        ),
        fan: OA\Fan::All,
    )]
    #[Route('/api/stream/video', name: 'stream_original_video', methods: ['GET', 'HEAD'])]
    public function video(Request $request): Response
    {
        $owner = $this->owner($request);
        if ($owner === null) {
            return $this->forbidden('A valid media signature or authenticated user is required.');
        }
        try {
            $id = PublicId::fromString($request->query->getString('id'));
            $party = self::party($request);
            $source = $this->videos->getSourceMetadata($id, $party === null
                ? $this->ownScope($owner, $id)
                : $this->access->videoScope($owner, $id, $party));
        } catch (\InvalidArgumentException|ConflictException) {
            return $this->forbidden('Playback media is unavailable.');
        }
        // A disc title opens only through FFmpeg's disc input; its ISO image is a regular file all the same.
        return $source === null || $source->discTitle !== null
            ? $this->notFound('Playback media is unavailable.')
            : $this->original($source->filePath, $source->mimeType);
    }

    #[OA\Operation\Get(
        path: '/api/stream/original/track',
        summary: 'Deliver authorized track audio with byte ranges',
    )]
    #[OA\Operation\Head(
        path: '/api/stream/original/track',
        summary: 'Return the track audio response headers without a body',
    )]
    #[OA\Parameter(
        name: 'id',
        in: 'query',
        required: true,
        schema: new OA\Schema(type: 'string'),
        fan: OA\Fan::All,
    )]
    #[OA\Parameter(
        name: 'party',
        in: 'query',
        required: false,
        description: 'Public ID of the party this playback follows; a signed URL carries it inside its signature. Once the owner\'s own libraries refuse the media, the party admits it while the owner is a live member of it and the media is its current item or waits in its queue.',
        schema: new OA\Schema(type: 'string', pattern: PublicId::SCHEMA_PATTERN),
        fan: OA\Fan::All,
    )]
    #[OA\Response(
        response: 200,
        description: 'Track audio',
        fan: OA\Fan::All,
    )]
    #[OA\Response(
        response: 206,
        description: 'Byte range',
        fan: OA\Fan::All,
    )]
    #[OA\Response(
        response: 400,
        description: 'Invalid audio presentation mode, rendition format or bitrate',
        content: new OA\MediaType\Json(
            schema: new OA\Schema(ref: ApiError::class),
        ),
        fan: OA\Fan::All,
    )]
    #[OA\Response(
        response: 403,
        description: 'Media access denied',
        content: new OA\MediaType\Json(
            schema: new OA\Schema(ref: ApiError::class),
        ),
        fan: OA\Fan::All,
    )]
    #[OA\Response(
        response: 404,
        description: 'Playback media is unavailable',
        content: new OA\MediaType\Json(
            schema: new OA\Schema(ref: ApiError::class),
        ),
        fan: OA\Fan::All,
    )]
    #[OA\Response(
        response: 409,
        description: 'The track file, or a symlink on its path, leads outside its library (reason `media_unavailable`), or the completed rendition is unavailable or the selected audio cannot be copied; negotiate delivery again. The error details carry the reason.',
        content: new OA\MediaType\Json(
            schema: new OA\Schema(ref: ApiError::class),
        ),
        fan: OA\Fan::All,
    )]
    #[OA\Response(
        response: 503,
        description: 'The stream copy is not ready after the whole start wait, because every audio slot stayed busy or the file is long. The copy goes on; retry after the Retry-After delay to follow it. The error details carry reason audio_slots_busy.',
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
        fan: OA\Fan::All,
    )]
    #[Route('/api/stream/original/track', name: 'stream_original_track', methods: ['GET', 'HEAD'])]
    public function track(Request $request): Response
    {
        $owner = $this->owner($request);
        if ($owner === null) {
            return $this->forbidden('A valid media signature or authenticated user is required.');
        }
        try {
            $id = PublicId::fromString($request->query->getString('id'));
            $this->access->assertTrackAccess($owner, $id, self::party($request));
        } catch (\InvalidArgumentException|ConflictException) {
            return $this->forbidden('Playback media is unavailable.');
        }
        try {
            $path = $this->tracks->resolveTrackPath($id);
            $metadata = $this->tracks->getTrackMetadata($id);
        } catch (\InvalidArgumentException) {
            return $this->forbidden('Playback media is unavailable.');
        }
        $mode = $request->query->getString('mode');
        if (!in_array($mode, ['', 'copy'], true)) {
            return $this->errorResponse('Invalid audio presentation mode.');
        }
        if ($mode === 'copy') {
            $index = $request->query->getString('index');
            if ($request->query->getString('format') !== 'aac' || $request->query->getString('container') !== 'mp4'
                || $request->query->getString('bitrate') !== '' || !ctype_digit($index)
                || $metadata->streamIndex !== (int) $index || $metadata->codec !== 'aac' || $metadata->sourceHash === null) {
                return $this->errorResponse('The selected audio cannot be copied.', Response::HTTP_CONFLICT, ['reason' => 'source_stream_metadata_unavailable']);
            }
            return $this->rendition($request, 'copy', fn (): AudioRendition => $this->renditions->findCompleteCopy($id->toString(), $path, $metadata->sourceHash, $metadata->streamIndex)
                ?? $this->renditions->openCopy($id->toString(), $path, $metadata->sourceHash, $metadata->streamIndex));
        }
        $format = $request->query->getString('format');
        if ($format !== '') {
            if ($this->executionPolicy->permits(MediaOperation::AudioEncode) && $this->settings->get(TranscodeSettingDefinitions::ENABLED) !== true) {
                return $this->forbidden('Audio transcoding is turned off on this server.');
            }
            $target = AudioRenditionFormat::tryFrom($format);
            $bitrate = $request->query->getString('bitrate');
            if ($target === null || !ctype_digit($bitrate) || (int) $bitrate < 1) {
                return $this->errorResponse('Invalid rendition format or bitrate.');
            }
            $cached = $this->renditions->findComplete($id->toString(), $path, $target, (int) $bitrate);
            return $cached === null ? $this->negotiateAgain() : $this->file((string) $cached->path, $target->mimeType());
        }
        return $this->original($path, $metadata->mimeType);
    }

    #[OA\Operation\Get(
        path: SpokenDelivery::PATH,
        summary: 'Deliver a file of a book or an episode',
        description: 'The signed address that `/api/stream/delivery` gives for the kind `spoken`: the file itself, a copy of its audio in MP4 (`mode=copy`), or its conversion (`format`). A conversion that still runs is sent from its beginning and has no byte ranges.',
    )]
    #[OA\Operation\Head(
        path: SpokenDelivery::PATH,
        summary: 'Return the headers of a file of a book or an episode without a body',
    )]
    #[OA\Parameter(name: 'id', in: 'query', description: 'Public ID of the file', required: true, schema: new OA\Schema(type: 'string'), fan: OA\Fan::All)]
    #[OA\Response(response: 200, description: 'The audio of the file', fan: OA\Fan::All)]
    #[OA\Response(response: 206, description: 'Byte range', fan: OA\Fan::All)]
    #[OA\Response(
        response: 403,
        description: 'Media access denied, or audio conversion is turned off',
        content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
        fan: OA\Fan::All,
    )]
    #[OA\Response(
        response: 409,
        description: 'The file is gone or a symlink on its path leads outside its library, its copy or conversion failed, or none was negotiated; negotiate delivery again',
        content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
        fan: OA\Fan::All,
    )]
    #[OA\Response(
        response: 503,
        description: 'The copy or the conversion has nothing to send yet after the whole start wait. It goes on; retry after the Retry-After delay to follow it. The error details carry reason audio_slots_busy.',
        headers: [
            new OA\Header(
                header: 'Retry-After',
                description: 'Seconds to wait before retrying',
                schema: new OA\Schema(type: 'integer', example: AudioRenditionBusyException::RETRY_AFTER_SECONDS),
            ),
        ],
        content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
        fan: OA\Fan::All,
    )]
    #[Route(SpokenDelivery::PATH, name: 'stream_original_spoken', methods: ['GET', 'HEAD'])]
    public function spoken(Request $request): Response
    {
        $owner = $this->owner($request);
        if ($owner === null) {
            return $this->forbidden('A valid media signature or authenticated user is required.');
        }
        try {
            $source = $this->spokenSources->source($owner, PublicId::fromString($request->query->getString('id')));
        } catch (\InvalidArgumentException|PlaybackMediaUnavailable) {
            return $this->forbidden('Playback media is unavailable.');
        }
        $file = $source->file;
        if ($request->query->getString('mode') === 'copy') {
            $codec = AudioRenditionFormat::tryFrom((string) $file->codec);
            if ($codec?->isCopied() !== true || $file->sourceHash === null || $file->streamIndex === null) {
                return $this->errorResponse('The selected audio cannot be copied.', Response::HTTP_CONFLICT, ['reason' => 'source_stream_metadata_unavailable']);
            }

            return $this->rendition($request, 'copy', fn (): ?AudioRendition => $this->renditions->openPreparedCopy($file->publicId->toString(), $source->path, $file->sourceHash, $file->streamIndex, $codec));
        }
        $format = AudioRenditionFormat::tryFrom($request->query->getString('format'));
        if ($format === null) {
            return $this->original($source->path, $source->mediaType());
        }
        if ($this->settings->get(TranscodeSettingDefinitions::ENABLED) !== true) {
            return $this->forbidden('Audio transcoding is turned off on this server.');
        }

        return $this->rendition($request, 'conversion', fn (): ?AudioRendition => $this->conversions->open($source, $format));
    }

    /** @param \Closure(): ?AudioRendition $open null when nobody negotiated the rendition */
    private function rendition(Request $request, string $work, \Closure $open): Response
    {
        try {
            $rendition = $open();
        } catch (AudioRenditionBusyException) {
            $response = $this->errorResponse('Every audio slot is busy. Try again shortly.', Response::HTTP_SERVICE_UNAVAILABLE, ['reason' => 'audio_slots_busy']);
            $response->headers->set('Retry-After', (string) AudioRenditionBusyException::RETRY_AFTER_SECONDS);

            return $response;
        } catch (AudioRenditionFailedException) {
            return $this->errorResponse("Audio {$work} failed.", Response::HTTP_CONFLICT, ['reason' => "{$work}_failed"]);
        }

        return match (true) {
            $rendition === null => $this->negotiateAgain(),
            $rendition->isComplete() => $this->file((string) $rendition->path, $rendition->mimeType()),
            default => ProgressiveAudioResponse::to($request, $rendition),
        };
    }

    private function negotiateAgain(): Response
    {
        return $this->errorResponse('Negotiate delivery again.', Response::HTTP_CONFLICT, ['reason' => 'artifact_unavailable']);
    }

    private function owner(Request $request): ?Uuid
    {
        if ($request->query->has('sig') || $request->query->has('exp') || $request->query->has('owner')) {
            if (!$this->validSignature($request)) {
                return null;
            }
            try {
                return Uuid::fromString($request->query->getString('owner'));
            } catch (\InvalidArgumentException) {
                return null;
            }
        }
        return $this->scopes->current()->getActorId();
    }

    /** Exactly the check playback outside a party makes. */
    private function ownScope(Uuid $owner, PublicId $id): LibraryReadScope
    {
        $this->access->assertVideoAccess($owner, $id);

        return $this->scopes->forUser($owner)->getLibraries();
    }

    /** @throws \InvalidArgumentException when the party is not a public ID */
    private static function party(Request $request): ?PublicId
    {
        $party = $request->query->all()['party'] ?? null;

        return $party === null ? null : PublicId::fromString(is_string($party) ? $party : '');
    }

    private function validSignature(Request $request): bool
    {
        $query = $request->query->all();
        $signature = $query['sig'] ?? null;
        $expiry = $query['exp'] ?? null;
        if (!is_string($signature) || !is_string($expiry) || !ctype_digit($expiry) || filter_var($expiry, FILTER_VALIDATE_INT) === false) {
            return false;
        }
        unset($query['sig'], $query['exp']);
        return $this->signatures->validateUrl($request->getPathInfo() . '?' . http_build_query($query), $signature, (int) $expiry);
    }

    private function original(string $path, string $mime): Response
    {
        $response = LibraryFileResponse::open($path);

        return $response === null ? $this->notFound('Playback media is unavailable.') : self::attachment($response, $mime);
    }

    /** A rendition the server encoded. */
    private function file(string $path, string $mime): Response
    {
        return is_file($path) && is_readable($path)
            ? self::attachment(new SwooleBinaryFileResponse($path), $mime)
            : $this->notFound('Playback media is unavailable.');
    }

    private static function attachment(SwooleBinaryFileResponse $response, string $mime): Response
    {
        $response->headers->set('Content-Type', $mime);
        $response->headers->set('Cache-Control', 'private, no-store');
        // Both act only on navigation; media elements, MSE and fetch read the body as before. The
        // disposition names no file because Symfony refuses a non-ASCII or `%` fallback name.
        $response->headers->set('Content-Disposition', ResponseHeaderBag::DISPOSITION_ATTACHMENT);
        $response->headers->set('Content-Security-Policy', "default-src 'none'; sandbox");
        return $response;
    }
}
