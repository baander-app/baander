<?php

declare(strict_types=1);

namespace App\Auth\Interface\Controller;

use App\Auth\Application\DTO\AdministratorActionPage;
use App\Auth\Application\Query\AdministratorAction\ListAdministratorActionsQuery;
use App\Auth\Interface\Resource\AdministratorActionResource;
use App\Shared\Interface\Attribute\CliCounterpart;
use App\Shared\Interface\Controller\ApiResponsesTrait;
use App\Shared\Interface\DTO\ApiError;
use App\Shared\Interface\Request\QueryParameters;
use OpenApi\Spec as OA;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The recorded actions of administrators, for super admins. `app:admin-action:list` dispatches the
 * same query.
 */
#[OA\Tag(name: 'Admin / Administrator Actions', description: 'Who ended a party, changed a setting and the like')]
#[Route('/api/admin/actions', name: 'admin_actions_')]
#[IsGranted('ROLE_SUPER_ADMIN')]
final class AdminActionController
{
    use ApiResponsesTrait;

    public function __construct(
        private readonly MessageBusInterface $bus,
    ) {
    }

    #[OA\Operation\Get(
        path: '/api/admin/actions',
        summary: 'List the administrator actions of the past year, newest first',
        parameters: [
            new OA\Parameter(
                name: 'limit',
                in: 'query',
                description: 'Results per page',
                schema: new OA\Schema(
                    type: 'integer',
                    minimum: 1,
                    maximum: 100,
                    default: 50,
                ),
            ),
            new OA\Parameter(
                name: 'offset',
                in: 'query',
                description: 'Result offset',
                schema: new OA\Schema(
                    type: 'integer',
                    minimum: 0,
                    default: 0,
                ),
            ),
        ],
        responses: [
            new OA\Response(
                response: '200',
                description: 'One page of administrator actions',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(
                        type: 'object',
                        properties: [
                            'data' => new OA\Schema(
                                type: 'array',
                                items: new OA\Schema(ref: AdministratorActionResource::class),
                            ),
                            'meta' => new OA\Schema(
                                type: 'object',
                                properties: [
                                    'total' => new OA\Schema(type: 'integer'),
                                    'limit' => new OA\Schema(type: 'integer'),
                                    'offset' => new OA\Schema(type: 'integer'),
                                ],
                                required: ['total', 'limit', 'offset'],
                            ),
                        ],
                        required: ['data', 'meta'],
                    ),
                ),
            ),
            new OA\Response(
                response: '400',
                description: 'Invalid pagination',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(ref: ApiError::class),
                ),
            ),
        ],
    )]
    #[Route('', name: 'list', methods: ['GET'])]
    #[CliCounterpart('app:admin-action:list')]
    public function list(Request $request): JsonResponse
    {
        $pagination = QueryParameters::pagination($request->query, ListAdministratorActionsQuery::DEFAULT_LIMIT, ListAdministratorActionsQuery::MAX_LIMIT);

        $page = $this->bus->dispatch(new ListAdministratorActionsQuery($pagination->limit, $pagination->offset))->last(HandledStamp::class)?->getResult();
        assert($page instanceof AdministratorActionPage);

        return new JsonResponse([
            'data' => AdministratorActionResource::collection($page->actions),
            'meta' => [
                'total' => $page->total,
                'limit' => $pagination->limit,
                'offset' => $pagination->offset,
            ],
        ]);
    }
}
