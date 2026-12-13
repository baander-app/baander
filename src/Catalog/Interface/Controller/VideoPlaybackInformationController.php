<?php

declare(strict_types=1);

namespace App\Catalog\Interface\Controller;

use App\Auth\Application\Port\AuthenticatedUserIdentityInterface;
use App\Catalog\Application\Port\VideoPlaybackInformationPort;
use App\Catalog\Application\Port\VideoPortInterface;
use App\Catalog\Interface\Resource\VideoPlaybackInformationResource;
use App\Library\Application\Port\LibraryReadScopeProviderInterface;
use App\Party\Application\Port\PartyPlaybackGrantPortInterface;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use OpenApi\Spec as OA;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

#[OA\Tag(
    name: 'Catalog',
    description: 'Album, artist, song, movie, and genre management endpoints',
)]
#[Route('/api/videos/{publicId}', name: 'video_playback_', requirements: [
    'publicId' => PublicId::PATTERN,
])]
final readonly class VideoPlaybackInformationController
{
    public function __construct(
        private VideoPlaybackInformationPort $information,
        private LibraryReadScopeProviderInterface $scopes,
        private Security $security,
        private VideoPortInterface $videos,
        private PartyPlaybackGrantPortInterface $parties,
    ) {
    }

    #[Route('/playback-information', name: 'information', methods: ['GET'])]
    #[OA\Operation\Get(
        summary: 'Get available video tracks, chapters and timeline previews',
        parameters: [
            new OA\Parameter(
                name: 'party',
                in: 'query',
                required: false,
                description: 'Public ID of the party this playback follows. Once the caller\'s own libraries do not show the video, the party\'s playback grant opens the libraries that hold it while the caller is a live member of the party and the video is its current item or waits in its queue',
                schema: new OA\Schema(type: 'string', pattern: PublicId::SCHEMA_PATTERN),
            ),
        ],
        responses: [
            new OA\Response(
                response: '200',
                description: 'Playback information',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(
                        type: 'object',
                        properties: [
                            'data' => new OA\Schema(ref: VideoPlaybackInformationResource::class),
                        ],
                    ),
                ),
            ),
            new OA\Response(response: '404', description: 'Video unavailable'),
        ],
    )]
    public function information(string $publicId, Request $request): JsonResponse
    {
        $information = $this->read($publicId, $request, $this->information->information(...));
        if ($information === null) {
            throw new NotFoundHttpException('Video unavailable.');
        }

        return new JsonResponse([
            'data' => VideoPlaybackInformationResource::from($information),
        ], headers: [
            'Cache-Control' => 'private, no-store',
        ]);
    }

    #[Route('/timeline-preview', name: 'preview', methods: ['GET'])]
    #[OA\Operation\Get(
        summary: 'Get an authorized video timeline contact sheet',
        parameters: [
            new OA\Parameter(
                name: 'party',
                in: 'query',
                required: false,
                description: 'Public ID of the party this playback follows. Once the caller\'s own libraries do not show the video, the party\'s playback grant opens the libraries that hold it while the caller is a live member of the party and the video is its current item or waits in its queue',
                schema: new OA\Schema(type: 'string', pattern: PublicId::SCHEMA_PATTERN),
            ),
        ],
        responses: [
            new OA\Response(
                response: '200',
                description: 'Timeline contact sheet',
                content: new OA\MediaType(mediaType: 'image/jpeg'),
            ),
            new OA\Response(response: '404', description: 'Video or preview unavailable'),
        ],
    )]
    public function preview(string $publicId, Request $request): BinaryFileResponse
    {
        $image = $this->read($publicId, $request, $this->information->image(...));
        if ($image === null) {
            throw new NotFoundHttpException('Preview unavailable.');
        }

        return new BinaryFileResponse($image, headers: [
            'Content-Type' => 'image/jpeg',
            'Cache-Control' => 'private, no-store',
        ], public: false);
    }

    /**
     * Reads the video in the caller's own libraries; once those show nothing, in the libraries the
     * party the request names opens through its playback grant.
     *
     * @template T
     * @param \Closure(PublicId, LibraryReadScope): ?T $read
     * @return ?T
     */
    private function read(string $publicId, Request $request, \Closure $read): mixed
    {
        $id = PublicId::fromString($publicId);

        return $read($id, $this->scopes->current()) ?? $this->throughParty($id, $request, $read);
    }

    /**
     * @template T
     * @param \Closure(PublicId, LibraryReadScope): ?T $read
     * @return ?T
     */
    private function throughParty(PublicId $id, Request $request, \Closure $read): mixed
    {
        $party = $request->query->all()['party'] ?? null;
        $member = $this->security->getUser();
        $video = $party === null || !$member instanceof AuthenticatedUserIdentityInterface ? null : $this->videos->findByPublicId($id);
        if ($video === null) {
            return null;
        }
        try {
            $grant = $this->parties->grant(Uuid::fromString($member->getId()), PublicId::fromString(is_string($party) ? $party : ''), $video->getId());
        } catch (\InvalidArgumentException) {
            throw new BadRequestHttpException('Invalid party.');
        }

        return $grant === null ? null : $read($id, $this->parties->videoScope($grant));
    }
}
