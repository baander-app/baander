<?php

declare(strict_types=1);

namespace App\Catalog\Interface\Controller;

use App\Auth\Application\Port\AuthenticatedUserIdentityInterface;
use App\Catalog\Application\Port\MemberViewingReadInterface;
use App\Catalog\Interface\Resource\EpisodeSuccessorResource;
use App\Catalog\Interface\Resource\ViewingPageResource;
use App\Library\Application\Port\LibraryReadScopeProviderInterface;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Interface\Request\QueryParameters;
use OpenApi\Spec as OA;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\UnauthorizedHttpException;
use Symfony\Component\Routing\Attribute\Route;

#[OA\Tag(name: 'Catalog', description: 'Album, artist, song, movie, and genre management endpoints')]
final readonly class MemberViewingController
{
    public function __construct(
        private MemberViewingReadInterface $viewing,
        private LibraryReadScopeProviderInterface $scopes,
        private Security $security,
    ) {}

    #[Route('/api/user/continue-watching', name: 'member_continue_watching', methods: ['GET'])]
    #[OA\Operation\Get(
        operationId: 'getContinueWatching',
        summary: 'Resume unfinished movies and episodes',
        parameters: [
            new OA\Parameter(name: 'kind', in: 'query', schema: new OA\Schema(type: 'string', enum: ['movie', 'episode'])),
            new OA\Parameter(name: 'offset', in: 'query', schema: new OA\Schema(type: 'integer', minimum: 0, default: 0)),
            new OA\Parameter(name: 'limit', in: 'query', schema: new OA\Schema(type: 'integer', minimum: 1, maximum: 100, default: 20)),
        ],
        responses: [
            new OA\Response(response: '200', description: 'Personal resume positions', content: new OA\MediaType\Json(schema: new OA\Schema(type: 'object', properties: ['data' => new OA\Schema(ref: ViewingPageResource::class)], required: ['data']))),
            new OA\Response(response: '400', description: 'Invalid query parameter'),
            new OA\Response(response: '401', description: 'Authentication required'),
        ],
    )]
    public function continueWatching(Request $request): JsonResponse
    {
        return $this->response(ViewingPageResource::from($this->viewing->continueWatching(
            $this->member(),
            $this->scopes->current(),
            QueryParameters::optionalChoice($request->query, 'kind', ['movie', 'episode']),
            QueryParameters::integer($request->query, 'offset', 0, 0, 1000000),
            QueryParameters::integer($request->query, 'limit', 20, 1, 100),
        )));
    }

    #[Route('/api/user/up-next', name: 'member_up_next', methods: ['GET'])]
    #[OA\Operation\Get(
        operationId: 'getUpNext',
        summary: 'Get the next unwatched episode in active series',
        parameters: [
            new OA\Parameter(name: 'offset', in: 'query', schema: new OA\Schema(type: 'integer', minimum: 0, default: 0)),
            new OA\Parameter(name: 'limit', in: 'query', schema: new OA\Schema(type: 'integer', minimum: 1, maximum: 100, default: 20)),
        ],
        responses: [
            new OA\Response(response: '200', description: 'Personal next episodes', content: new OA\MediaType\Json(schema: new OA\Schema(type: 'object', properties: ['data' => new OA\Schema(ref: ViewingPageResource::class)], required: ['data']))),
            new OA\Response(response: '400', description: 'Invalid query parameter'),
            new OA\Response(response: '401', description: 'Authentication required'),
        ],
    )]
    public function upNext(Request $request): JsonResponse
    {
        return $this->response(ViewingPageResource::from($this->viewing->upNext(
            $this->member(),
            $this->scopes->current(),
            QueryParameters::integer($request->query, 'offset', 0, 0, 1000000),
            QueryParameters::integer($request->query, 'limit', 20, 1, 100),
        )));
    }

    #[Route('/api/tv/episodes/{episodeId}/videos/{videoId}/up-next', name: 'episode_up_next', requirements: ['episodeId' => PublicId::PATTERN, 'videoId' => PublicId::PATTERN], methods: ['GET'])]
    #[OA\Operation\Get(
        operationId: 'getEpisodeSuccessor',
        summary: 'Get the successor and first credits for an available episode file',
        responses: [
            new OA\Response(response: '200', description: 'Episode transition information', content: new OA\MediaType\Json(schema: new OA\Schema(type: 'object', properties: ['data' => new OA\Schema(ref: EpisodeSuccessorResource::class)], required: ['data']))),
            new OA\Response(response: '401', description: 'Authentication required'),
            new OA\Response(response: '404', description: 'Episode file unavailable'),
        ],
    )]
    public function successor(string $episodeId, string $videoId): JsonResponse
    {
        $data = $this->viewing->successor($this->member(), PublicId::fromString($episodeId), PublicId::fromString($videoId), $this->scopes->current())
            ?? throw new NotFoundHttpException('Episode file unavailable.');

        return $this->response(EpisodeSuccessorResource::from($data));
    }

    private function member(): Uuid
    {
        $member = $this->security->getUser();
        if (!$member instanceof AuthenticatedUserIdentityInterface) {
            throw new UnauthorizedHttpException('Bearer');
        }

        return Uuid::fromString($member->getId());
    }

    /** @param array<string,mixed> $data */
    private function response(array $data): JsonResponse
    {
        return new JsonResponse(['data' => $data], headers: ['Cache-Control' => 'private, no-store']);
    }
}
