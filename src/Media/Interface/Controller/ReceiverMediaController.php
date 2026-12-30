<?php

declare(strict_types=1);

namespace App\Media\Interface\Controller;

use App\Catalog\Application\Port\VideoPortInterface;
use App\Media\Application\Port\PlaybackMediaAccessInterface;
use App\Media\Application\Port\PlaybackMediaUnavailable;
use App\Media\Application\Port\SpokenSourcePortInterface;
use App\Media\Application\Port\StreamPortInterface;
use App\Media\Application\Service\SpokenConversion;
use App\Media\Interface\Http\ProgressiveAudioResponse;
use App\Session\Application\Port\ReceiverPlaybackGrantInterface;
use App\Shared\Application\Exception\ConflictException;
use App\Shared\Application\Port\SystemSettingsPortInterface;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Interface\Controller\ApiResponsesTrait;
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
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\Routing\Attribute\Route;
use SwooleBundle\SwooleBundle\Bridge\Symfony\HttpFoundation\SwooleBinaryFileResponse;

#[OA\Tag(name: 'Media', description: 'Media file and streaming endpoints')]
#[Route('/api/receiver', name: 'receiver_')]
final readonly class ReceiverMediaController
{
    use ApiResponsesTrait;

    public function __construct(
        private ReceiverPlaybackGrantInterface $grants,
        private PlaybackMediaAccessInterface $access,
        private StreamPortInterface $streams,
        private VideoPortInterface $videos,
        private AudioRenditionPortInterface $renditions,
        private MediaExecutionPolicyInterface $executionPolicy,
        private SystemSettingsPortInterface $settings,
        private SpokenSourcePortInterface $spokenSources,
        private SpokenConversion $conversions,
    ) {}

    #[OA\Operation\Get(
        path: '/api/receiver/track',
        summary: 'Deliver a granted receiver track',
        parameters: [
            new OA\Parameter(name: 'token', in: 'query', required: true, schema: new OA\Schema(type: 'string')),
        ],
        responses: [
            new OA\Response(response: '200', description: 'Track audio'),
            new OA\Response(response: '206', description: 'Byte range'),
            new OA\Response(response: '404', description: 'Receiver grant or media not found'),
        ],
    )]
    #[OA\Operation\Head(
        path: '/api/receiver/track',
        summary: 'Return granted receiver track headers without a body',
        responses: [new OA\Response(response: '200', description: 'Track headers')],
    )]
    #[Route('/track', name: 'track', methods: ['GET', 'HEAD'])]
    public function track(Request $request): Response
    {
        $grant = $this->grant($request, 'song');
        if ($grant === null) {
            return $this->notFound('Playback media is unavailable.');
        }
        try {
            $owner = Uuid::fromString($grant['user_id']);
            $id = PublicId::fromString($grant['media_public_id']);
            $this->access->assertTrackAccess($owner, $id);
            $path = $this->streams->resolveTrackPath($id);
            $metadata = $this->streams->getTrackMetadata($id);
        } catch (\InvalidArgumentException|ConflictException|PlaybackMediaUnavailable) {
            return $this->notFound('Playback media is unavailable.');
        }

        return $this->audio(
            $request,
            $grant,
            $path,
            $metadata->mimeType,
            fn (AudioRenditionFormat $format, int $bitrate): AudioRendition => $this->renditions->open($id->toString(), $path, $format, $bitrate),
        );
    }

    #[OA\Operation\Get(
        path: '/api/receiver/spoken',
        summary: 'Deliver a file of a granted book or episode',
        parameters: [
            new OA\Parameter(name: 'token', in: 'query', required: true, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(
                name: 'file',
                in: 'query',
                description: 'Public ID of one of the files that `/api/spoken-items/{publicId}` lists; a grant is for all of them',
                required: true,
                schema: new OA\Schema(type: 'string', pattern: PublicId::SCHEMA_PATTERN),
            ),
        ],
        responses: [
            new OA\Response(response: '200', description: 'The audio of the file'),
            new OA\Response(response: '206', description: 'Byte range'),
            new OA\Response(response: '404', description: 'Receiver grant or media not found, or a file of another item'),
        ],
    )]
    #[OA\Operation\Head(
        path: '/api/receiver/spoken',
        summary: 'Return the headers of a granted file without a body',
        responses: [new OA\Response(response: '200', description: 'File headers')],
    )]
    #[Route('/spoken', name: 'spoken', methods: ['GET', 'HEAD'])]
    public function spoken(Request $request): Response
    {
        $grant = $this->grant($request, 'spoken');
        if ($grant === null) {
            return $this->notFound('Playback media is unavailable.');
        }
        try {
            $source = $this->spokenSources->source(Uuid::fromString($grant['user_id']), PublicId::fromString($request->query->getString('file')));
        } catch (\InvalidArgumentException|ConflictException) {
            return $this->notFound('Playback media is unavailable.');
        }

        return $source->file->item->toString() === $grant['media_public_id']
            // There is one conversion of a file, whatever bit rate the grant names.
            ? $this->audio($request, $grant, $source->path, $source->mediaType(), fn (AudioRenditionFormat $format): ?AudioRendition => $this->conversions->open($source, $format))
            : $this->notFound('Playback media is unavailable.');
    }

    /**
     * @param array<string,mixed> $grant
     * @param \Closure(AudioRenditionFormat, int): ?AudioRendition $open null when the owner has not negotiated the rendition
     */
    private function audio(Request $request, array $grant, string $path, string $mimeType, \Closure $open): Response
    {
        if (!is_file($path) || !is_readable($path)) {
            return $this->notFound('Playback media is unavailable.');
        }
        $delivery = is_array($grant['delivery'] ?? null) ? $grant['delivery'] : ['kind' => 'original'];
        if (($delivery['kind'] ?? null) === 'original') {
            return $this->original($path, $mimeType);
        }
        $format = AudioRenditionFormat::tryFrom((string) ($delivery['format'] ?? ''));
        if ($format === null || ($delivery['kind'] ?? null) !== 'rendition') {
            return $this->notFound('Playback media is unavailable.');
        }
        if ($this->executionPolicy->permits(MediaOperation::AudioEncode)
            && $this->settings->get(TranscodeSettingDefinitions::ENABLED) !== true) {
            return $this->forbidden('Audio transcoding is turned off on this server.');
        }
        $maxBitrate = max(1, (int) $this->settings->get(TranscodeSettingDefinitions::MAX_BITRATE)) * 1000;
        $bitrate = isset($delivery['bitrate']) && is_int($delivery['bitrate'])
            ? min($delivery['bitrate'], $maxBitrate)
            : $maxBitrate;
        try {
            $rendition = $open($format, $bitrate);
        } catch (MediaEncodingProhibitedException $error) {
            return $this->forbidden($error->getMessage());
        } catch (AudioRenditionBusyException) {
            $response = $this->errorResponse('Every audio slot is busy; try again shortly.', Response::HTTP_SERVICE_UNAVAILABLE);
            $response->headers->set('Retry-After', '2');

            return $response;
        } catch (AudioRenditionFailedException) {
            return $this->errorResponse('Audio transcoding failed.', Response::HTTP_CONFLICT);
        }
        if ($rendition === null) {
            return $this->errorResponse('Negotiate delivery again.', Response::HTTP_CONFLICT, ['reason' => 'artifact_unavailable']);
        }
        if ($rendition->isComplete() && is_file((string) $rendition->path)) {
            return self::attachment(new SwooleBinaryFileResponse((string) $rendition->path), $rendition->mimeType());
        }

        return ProgressiveAudioResponse::to($request, $rendition);
    }

    #[OA\Operation\Get(
        path: '/api/receiver/video',
        summary: 'Deliver a granted receiver original video',
        parameters: [
            new OA\Parameter(name: 'token', in: 'query', required: true, schema: new OA\Schema(type: 'string')),
        ],
        responses: [
            new OA\Response(response: '200', description: 'Original video'),
            new OA\Response(response: '206', description: 'Byte range'),
            new OA\Response(response: '404', description: 'Receiver grant or media not found'),
        ],
    )]
    #[OA\Operation\Head(
        path: '/api/receiver/video',
        summary: 'Return granted receiver video headers without a body',
        responses: [new OA\Response(response: '200', description: 'Video headers')],
    )]
    #[Route('/video', name: 'video', methods: ['GET', 'HEAD'])]
    public function video(Request $request): Response
    {
        $grant = $this->grant($request, 'video');
        if ($grant === null) {
            return $this->notFound('Playback media is unavailable.');
        }
        $delivery = is_array($grant['delivery'] ?? null) ? $grant['delivery'] : [];
        if (($delivery['kind'] ?? null) !== 'original') {
            return $this->notFound('Playback media is unavailable.');
        }
        try {
            $owner = Uuid::fromString($grant['user_id']);
            $id = PublicId::fromString($grant['media_public_id']);
            $source = $this->videos->getSourceMetadata($id, $this->access->videoScope($owner, $id));
        } catch (\InvalidArgumentException|ConflictException|PlaybackMediaUnavailable) {
            return $this->notFound('Playback media is unavailable.');
        }
        return $source === null || $source->discTitle !== null
            ? $this->notFound('Playback media is unavailable.')
            : $this->original($source->filePath, $source->mimeType);
    }

    /** @return array<string,mixed>|null */
    private function grant(Request $request, string $kind): ?array
    {
        $token = $request->query->getString('token');
        $grant = $this->grants->resolve($token);

        return $grant !== null && ($grant['media_kind'] ?? null) === $kind ? $grant : null;
    }

    private function original(string $path, string $mimeType): Response
    {
        $response = LibraryFileResponse::open($path);

        return $response === null ? $this->notFound('Playback media is unavailable.') : self::attachment($response, $mimeType);
    }

    private static function attachment(SwooleBinaryFileResponse $response, string $mimeType): Response
    {
        $response->headers->set('Content-Type', $mimeType);
        $response->headers->set('Cache-Control', 'private, no-store');
        $response->headers->set('Content-Disposition', ResponseHeaderBag::DISPOSITION_ATTACHMENT);
        $response->headers->set('Content-Security-Policy', "default-src 'none'; sandbox");

        return $response;
    }
}
