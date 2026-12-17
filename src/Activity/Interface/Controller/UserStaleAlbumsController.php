<?php

declare(strict_types=1);

namespace App\Activity\Interface\Controller;

use App\Activity\Application\Port\StaleAlbumsReadInterface;
use App\Activity\Infrastructure\ActivityEnrichmentService;
use App\Activity\Interface\Resource\RecentItemResource;
use App\Auth\Application\Port\AuthenticatedUserIdentityInterface;
use App\Shared\Application\Http\PublicOrigins;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Interface\Controller\ApiResponsesTrait;
use App\Shared\Interface\DTO\ApiError;
use OpenApi\Spec as OA;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

#[OA\Tag(name: 'User', description: 'User-specific data endpoints')]
#[Route('/api/user', name: 'user_')]
final class UserStaleAlbumsController
{
    use ApiResponsesTrait;

    private const int NOT_PLAYED_DAYS = 90;
    private const int LIMIT = 20;

    public function __construct(
        private readonly Security $security,
        private readonly StaleAlbumsReadInterface $staleAlbums,
        private readonly ActivityEnrichmentService $enrichmentService,
        private readonly PublicOrigins $publicOrigins,
        private readonly ClockInterface $clock,
    ) {
    }

    /**
     * Get the albums the authenticated user has not played for a while.
     */
    #[OA\Operation\Get(
        path: '/api/user/albums/not-played',
        summary: 'Get albums not played in a while',
        description: 'Albums whose newest song play is more than 90 days old, most played first, at most 20. '
            . 'Each item has the shape of a recent item; its publicId is the album\'s, its playCount sums the plays of the album\'s songs '
            . 'and its lastPlayedAt is the newest of them. Albums outside the user\'s libraries are left out.',
        responses: [
            new OA\Response(
                response: '200',
                description: 'Success',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(
                        type: 'object',
                        properties: [
                            'data' => new OA\Schema(
                                type: 'array',
                                items: new OA\Schema(ref: RecentItemResource::class),
                            ),
                        ],
                    ),
                ),
            ),
            new OA\Response(
                response: '401',
                description: 'Not authenticated',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(ref: ApiError::class),
                ),
            ),
        ],
    )]
    #[Route('/albums/not-played', name: 'albums_not_played', methods: ['GET'])]
    public function notPlayed(Request $request): JsonResponse
    {
        $user = $this->security->getUser();
        if (!$user instanceof AuthenticatedUserIdentityInterface) {
            return $this->unauthorized();
        }

        $plays = $this->staleAlbums->lastPlayedBefore(
            Uuid::fromString($user->getId()),
            $this->clock->now()->modify('-' . self::NOT_PLAYED_DAYS . ' days'),
            self::LIMIT,
        );
        $items = $this->enrichmentService->enrichAlbumPlays($plays, $this->publicOrigins->forRequest($request));

        return $this->successResponse(array_map(RecentItemResource::from(...), $items));
    }
}
