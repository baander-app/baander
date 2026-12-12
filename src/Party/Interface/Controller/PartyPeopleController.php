<?php

declare(strict_types=1);

namespace App\Party\Interface\Controller;

use App\Auth\Application\Port\AuthenticatedUserIdentityInterface;
use App\Party\Application\Service\PartyPeopleSearch;
use App\Party\Interface\Resource\PartyPersonResource;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Interface\Controller\ApiResponsesTrait;
use App\Shared\Interface\DTO\ApiError;
use OpenApi\Spec as OA;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

#[OA\Tag(name: 'Party', description: 'Watch party session endpoints')]
#[Route('/api/party/people', name: 'party_people_')]
final class PartyPeopleController
{
    use ApiResponsesTrait;

    public function __construct(
        private readonly PartyPeopleSearch $people,
    ) {
    }

    #[OA\Operation\Get(
        path: '/api/party/people',
        summary: 'Find people to invite to a party',
        description: 'Finds at most 10 enabled accounts that have not expired, guests included, whose display name contains the query, ignoring case. People the caller took part in parties with come first, the most recent first. Each person comes with their display name and public ID only; the search never matches or answers email addresses, and never finds the caller. A query shorter than 2 characters finds nobody. Only a caller who may host parties searches.',
        parameters: [
            new OA\Parameter(
                name: 'q',
                in: 'query',
                description: 'Part of a display name',
                required: false,
                schema: new OA\Schema(type: 'string', default: ''),
            ),
        ],
        responses: [
            new OA\Response(
                response: '200',
                description: 'Success',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(
                        type: 'object',
                        properties: [
                            'data' => new OA\Schema(type: 'array', items: new OA\Schema(ref: PartyPersonResource::class)),
                        ],
                    ),
                ),
            ),
            new OA\Response(response: '401', description: 'Not authenticated', content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class))),
            new OA\Response(
                response: '409',
                description: 'The caller may not host parties (`error.details.reason` `party_may_not_host`)',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
        ],
    )]
    #[Route('', name: 'search', methods: ['GET'])]
    public function search(Request $request, #[CurrentUser] AuthenticatedUserIdentityInterface $user): JsonResponse
    {
        $query = $request->query->all()['q'] ?? '';

        return $this->people->search(Uuid::fromString($user->getId()), is_string($query) ? $query : '')
            |> PartyPersonResource::collection(...)
            |> $this->successResponse(...);
    }
}
