<?php

declare(strict_types=1);

namespace App\SpokenAudio\Interface\Controller;

use App\Auth\Application\Port\AuthenticatedUserIdentityInterface;
use App\Library\Application\Port\LibraryReadScopeProviderInterface;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Interface\Controller\ApiResponsesTrait;
use App\Shared\Interface\DTO\ApiError;
use App\SpokenAudio\Application\Query\EpisodeFile;
use App\SpokenAudio\Application\Service\EpisodeRequests;
use App\SpokenAudio\Interface\Resource\PodcastEpisodeFileResource;
use OpenApi\Spec as OA;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Symfony\Component\HttpKernel\Exception\UnauthorizedHttpException;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;

#[OA\Tag(name: 'Podcasts', description: 'Podcast shows and episodes, and where the member stands in them')]
#[Route('/api/podcasts/episodes/{publicId}/file', requirements: ['publicId' => PublicId::PATTERN])]
final readonly class PodcastEpisodeFileController
{
    use ApiResponsesTrait;

    public function __construct(
        private EpisodeRequests $requests,
        private LibraryReadScopeProviderInterface $scopes,
        private Security $security,
        private RateLimiterFactoryInterface $podcastFetchUserLimiter,
    ) {}

    #[OA\Operation\Get(
        path: '/api/podcasts/episodes/{publicId}/file',
        operationId: 'podcastEpisodeFileShow',
        summary: 'Say how far the server is with the file of an episode',
        description: 'For a player that waits for it, about once a second. The state is no live update.',
        parameters: [
            new OA\Parameter(name: 'publicId', in: 'path', description: 'Episode public ID', required: true, schema: new OA\Schema(type: 'string', pattern: PublicId::SCHEMA_PATTERN)),
        ],
        responses: [
            new OA\Response(
                response: '200',
                description: 'The state of the file',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(type: 'object', properties: ['data' => new OA\Schema(ref: PodcastEpisodeFileResource::class)], required: ['data']),
                ),
            ),
            new OA\Response(
                response: '401',
                description: 'Authentication required',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
            new OA\Response(
                response: '404',
                description: 'Episode not found',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
        ],
    )]
    #[Route(name: 'podcast_episode_file_show', methods: ['GET'])]
    public function show(string $publicId): JsonResponse
    {
        return $this->answer($this->requests->state(PublicId::fromString($publicId), $this->scopes->current()));
    }

    #[OA\Operation\Post(
        path: '/api/podcasts/episodes/{publicId}/file',
        operationId: 'podcastEpisodeFileRequest',
        summary: 'Have the server get the file of an episode',
        description: 'Asking again for one that failed gives it a new beginning, and asking for one that is on its way or here changes nothing.',
        parameters: [
            new OA\Parameter(name: 'publicId', in: 'path', description: 'Episode public ID', required: true, schema: new OA\Schema(type: 'string', pattern: PublicId::SCHEMA_PATTERN)),
        ],
        responses: [
            new OA\Response(
                response: '200',
                description: 'The file is here',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(type: 'object', properties: ['data' => new OA\Schema(ref: PodcastEpisodeFileResource::class)], required: ['data']),
                ),
            ),
            new OA\Response(
                response: '202',
                description: 'The file is on its way',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(type: 'object', properties: ['data' => new OA\Schema(ref: PodcastEpisodeFileResource::class)], required: ['data']),
                ),
            ),
            new OA\Response(
                response: '401',
                description: 'Authentication required',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
            new OA\Response(
                response: '404',
                description: 'Episode not found',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
            new OA\Response(
                response: '429',
                description: 'The member had the server get 30 files within an hour',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
        ],
    )]
    #[Route(name: 'podcast_episode_file_request', methods: ['POST'])]
    public function request(string $publicId): JsonResponse
    {
        $file = $this->requests->ask(PublicId::fromString($publicId), $this->scopes->current(), $this->spend(...));

        return $this->answer($file, $file?->isHere() === true ? Response::HTTP_OK : Response::HTTP_ACCEPTED);
    }

    private function spend(): void
    {
        $member = $this->security->getUser();
        $allowance = $member instanceof AuthenticatedUserIdentityInterface
            ? $this->podcastFetchUserLimiter->create($member->getId())->consume()
            : throw new UnauthorizedHttpException('Bearer');
        if (!$allowance->isAccepted()) {
            throw new TooManyRequestsHttpException(
                max(1, $allowance->getRetryAfter()->getTimestamp() - time()),
                'You asked for many episodes in the last hour. Episodes that are here already play, and others can be fetched again later.',
            );
        }
    }

    private function answer(?EpisodeFile $file, int $status = Response::HTTP_OK): JsonResponse
    {
        return $file === null
            ? $this->notFound()
            : $this->json(['data' => PodcastEpisodeFileResource::from($file)], $status, ['Cache-Control' => 'private, no-store']);
    }
}
