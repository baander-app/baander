<?php

declare(strict_types=1);

namespace App\Catalog\Interface\Controller;

use App\Catalog\Application\Port\IntroDecisionStoreInterface;
use App\Library\Application\Port\LibraryReadScopeProviderInterface;
use App\Shared\Domain\Model\PublicId;
use OpenApi\Spec as OA;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

#[OA\Tag(name: 'Catalog', description: 'Album, artist, song, movie, and genre management endpoints')]
final readonly class EpisodeIntroController
{
    public function __construct(
        private IntroDecisionStoreInterface $decisions,
        private LibraryReadScopeProviderInterface $scopes,
    ) {}

    #[Route('/api/tv/episodes/{episodeId}/videos/{videoId}/intro-segments', name: 'tv_episode_intro_segments', requirements: [
        'episodeId' => PublicId::PATTERN,
        'videoId' => PublicId::PATTERN,
    ], methods: ['GET'])]
    #[OA\Operation\Get(
        operationId: 'getEpisodeIntroSegments',
        summary: 'Get intro intervals on the selected episode file',
        responses: [
            new OA\Response(response: '200', description: 'Intervals in source-file seconds', content: new OA\MediaType\Json(
                schema: new OA\Schema(type: 'object', required: ['data'], properties: [
                    'data' => new OA\Schema(type: 'object', required: ['segments'], properties: [
                        'segments' => new OA\Schema(type: 'array', items: new OA\Schema(type: 'object',
                            required: ['episodePublicId', 'type', 'start', 'end'], properties: [
                                'episodePublicId' => new OA\Schema(type: 'string'),
                                'type' => new OA\Schema(type: 'string', enum: ['intro']),
                                'start' => new OA\Schema(type: 'number'),
                                'end' => new OA\Schema(type: 'number'),
                            ],
                        )),
                    ]),
                ]),
            )),
            new OA\Response(response: '401', description: 'Authentication required'),
            new OA\Response(response: '404', description: 'Episode file unavailable'),
        ],
    )]
    public function __invoke(string $episodeId, string $videoId): JsonResponse
    {
        $information = $this->decisions->forPlayback(
            PublicId::fromString($episodeId),
            PublicId::fromString($videoId),
            $this->scopes->current(),
        ) ?? throw new NotFoundHttpException('Episode file unavailable.');

        $segments = [];
        foreach ($information['intervals'] as $interval) {
            $segments[] = [
                'episodePublicId' => $interval['episodePublicId'],
                'type' => 'intro',
                'start' => $interval['startMs'] / 1000,
                'end' => $interval['endMs'] / 1000,
            ];
        }

        return new JsonResponse(['data' => ['segments' => $segments]], headers: ['Cache-Control' => 'private, no-store']);
    }
}
