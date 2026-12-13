<?php

declare(strict_types=1);

namespace App\Party\Interface\Controller;

use App\Auth\Application\Port\AuthenticatedUserIdentityInterface;
use App\Party\Application\Command\DeletePartyRoomCommand;
use App\Party\Application\Service\PartyRoomViews;
use App\Party\Interface\Resource\PartyRoomResource;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Interface\Attribute\CliCounterpart;
use App\Shared\Interface\Controller\ApiResponsesTrait;
use App\Shared\Interface\DTO\ApiError;
use OpenApi\Spec as OA;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Super admins list every party room and delete any of them, as its owner's deletion does.
 * Ordinary administrators get 403. The app:party:room:* console commands read through the same
 * service and dispatch the same Application command.
 */
#[OA\Tag(name: 'Admin / Parties', description: 'Super-admin oversight of parties')]
#[Route('/api/admin/party-rooms', name: 'admin_party_rooms_')]
#[IsGranted('ROLE_SUPER_ADMIN')]
final class AdminPartyRoomController
{
    use ApiResponsesTrait;

    public function __construct(
        private readonly PartyRoomViews $views,
        private readonly MessageBusInterface $commandBus,
    ) {
    }

    #[OA\Operation\Get(
        path: '/api/admin/party-rooms',
        summary: 'List the party rooms',
        description: 'Every party room on the server, the oldest first, with its owner and the party running in it.',
        responses: [
            new OA\Response(
                response: '200',
                description: 'Success',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(type: 'object', properties: ['data' => new OA\Schema(type: 'array', items: new OA\Schema(ref: PartyRoomResource::class))]),
                ),
            ),
            new OA\Response(response: '403', description: 'The caller is not a super admin', content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class))),
        ],
    )]
    #[Route('', name: 'list', methods: ['GET'])]
    #[CliCounterpart('app:party:room:list')]
    public function list(): JsonResponse
    {
        return $this->views->all()
            |> PartyRoomResource::collection(...)
            |> $this->successResponse(...);
    }

    #[OA\Operation\Delete(
        path: '/api/admin/party-rooms/{publicId}',
        summary: 'Delete a party room as an administrator',
        description: 'Deletes the room whoever owns it, with the people it remembers and its ended parties, whose recaps go with them. A party running in the room plays on without it. The server log names the administrator; the owner is not told.',
        parameters: [
            new OA\Parameter(
                name: 'publicId',
                in: 'path',
                required: true,
                schema: new OA\Schema(type: 'string', minLength: PublicId::LENGTH, maxLength: PublicId::LENGTH, pattern: PublicId::SCHEMA_PATTERN),
            ),
        ],
        responses: [
            new OA\Response(response: '204', description: 'The room is deleted'),
            new OA\Response(response: '403', description: 'The caller is not a super admin', content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class))),
            new OA\Response(response: '404', description: 'No party room has the public ID', content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class))),
        ],
    )]
    #[Route('/{publicId}', name: 'delete', requirements: ['publicId' => PublicId::PATTERN], methods: ['DELETE'])]
    #[CliCounterpart('app:party:room:delete')]
    public function delete(string $publicId, #[CurrentUser] AuthenticatedUserIdentityInterface $user): JsonResponse
    {
        $this->commandBus->dispatch(new DeletePartyRoomCommand(
            roomId: PublicId::fromString($publicId),
            actorUserId: Uuid::fromString($user->getId()),
            byAdministrator: true,
        ));

        return $this->noContent();
    }
}
