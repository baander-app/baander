<?php

declare(strict_types=1);

namespace App\Party\Interface\Controller;

use App\Auth\Application\Port\AuthenticatedUserIdentityInterface;
use App\Party\Application\Command\EndPartySessionCommand;
use App\Party\Application\Command\RemovePartyMemberCommand;
use App\Party\Application\Service\PartyOversight;
use App\Party\Interface\Resource\PartyOverviewResource;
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
 * Super admins oversee every party: they read parties without taking part in them, end a party
 * and remove a member, each as an administrator whom the party's members are not told the name
 * of. Ordinary administrators get 403. The app:party:* console commands read through the same
 * service and dispatch the same Application commands.
 */
#[OA\Tag(name: 'Admin / Parties', description: 'Super-admin oversight of parties')]
#[Route('/api/admin/parties', name: 'admin_parties_')]
#[IsGranted('ROLE_SUPER_ADMIN')]
final class AdminPartyController
{
    use ApiResponsesTrait;

    public function __construct(
        private readonly PartyOversight $oversight,
        private readonly MessageBusInterface $commandBus,
    ) {
    }

    #[OA\Operation\Get(
        path: '/api/admin/parties',
        summary: 'List the running parties',
        description: 'Every party that has not ended, the oldest first, with its host, kind, current item, members, running time and the transcode slots its members hold. Reading does not make the caller a member, and the members see no change.',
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
                                items: new OA\Schema(ref: PartyOverviewResource::class),
                            ),
                        ],
                    ),
                ),
            ),
            new OA\Response(
                response: '403',
                description: 'The caller is not a super admin',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(ref: ApiError::class),
                ),
            ),
        ],
    )]
    #[Route('', name: 'list', methods: ['GET'])]
    #[CliCounterpart('app:party:list')]
    public function list(): JsonResponse
    {
        return $this->oversight->runningParties()
            |> PartyOverviewResource::collection(...)
            |> $this->successResponse(...);
    }

    #[OA\Operation\Get(
        path: '/api/admin/parties/{publicId}',
        summary: 'Get a party',
        description: 'The party, running or ended, as the list shows it. Reading does not make the caller a member, and the members see no change.',
        parameters: [
            new OA\Parameter(
                name: 'publicId',
                in: 'path',
                required: true,
                schema: new OA\Schema(
                    type: 'string',
                    minLength: PublicId::LENGTH,
                    maxLength: PublicId::LENGTH,
                    pattern: PublicId::SCHEMA_PATTERN,
                ),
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
                            'data' => new OA\Schema(ref: PartyOverviewResource::class),
                        ],
                    ),
                ),
            ),
            new OA\Response(
                response: '403',
                description: 'The caller is not a super admin',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(ref: ApiError::class),
                ),
            ),
            new OA\Response(
                response: '404',
                description: 'No party has the public ID',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(ref: ApiError::class),
                ),
            ),
        ],
    )]
    #[Route('/{publicId}', name: 'show', requirements: ['publicId' => PublicId::PATTERN], methods: ['GET'])]
    #[CliCounterpart('app:party:show')]
    public function show(string $publicId): JsonResponse
    {
        return PublicId::fromString($publicId)
            |> $this->oversight->party(...)
            |> PartyOverviewResource::from(...)
            |> $this->successResponse(...);
    }

    #[OA\Operation\Delete(
        path: '/api/admin/parties/{publicId}',
        summary: 'End a party as an administrator',
        description: 'Ends the party whoever hosts it, as the host\'s end does, and records that an administrator ended it: every member is taken out of it, gets the `party_ended_by_administrator` notice, which does not name the administrator, and may open the recap. Ending a party that has ended changes nothing.',
        parameters: [
            new OA\Parameter(
                name: 'publicId',
                in: 'path',
                required: true,
                schema: new OA\Schema(
                    type: 'string',
                    minLength: PublicId::LENGTH,
                    maxLength: PublicId::LENGTH,
                    pattern: PublicId::SCHEMA_PATTERN,
                ),
            ),
        ],
        responses: [
            new OA\Response(response: '204', description: 'The party has ended'),
            new OA\Response(
                response: '403',
                description: 'The caller is not a super admin',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(ref: ApiError::class),
                ),
            ),
            new OA\Response(
                response: '404',
                description: 'No party has the public ID',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(ref: ApiError::class),
                ),
            ),
        ],
    )]
    #[Route('/{publicId}', name: 'end', requirements: ['publicId' => PublicId::PATTERN], methods: ['DELETE'])]
    #[CliCounterpart('app:party:end')]
    public function end(string $publicId, #[CurrentUser] AuthenticatedUserIdentityInterface $user): JsonResponse
    {
        $this->commandBus->dispatch(new EndPartySessionCommand(
            sessionId: PublicId::fromString($publicId) |> $this->oversight->partyId(...),
            userId: Uuid::fromString($user->getId()),
            byAdministrator: true,
        ));

        return $this->noContent();
    }

    #[OA\Operation\Delete(
        path: '/api/admin/parties/{publicId}/members/{userPublicId}',
        summary: 'Remove a member as an administrator',
        description: 'Removes the user from the party as an administrator: their participation ends, their invitation is withdrawn and they are barred from joining or asking to join again, which no host can lift. Their devices get the `removed_by_administrator` notice, the other members a leave event with the same reason, neither naming the administrator, and the host role passes on when the user hosted the party. Naming a user who is not a member withdraws their invitation and bars nobody.',
        parameters: [
            new OA\Parameter(
                name: 'publicId',
                in: 'path',
                required: true,
                schema: new OA\Schema(
                    type: 'string',
                    minLength: PublicId::LENGTH,
                    maxLength: PublicId::LENGTH,
                    pattern: PublicId::SCHEMA_PATTERN,
                ),
            ),
            new OA\Parameter(
                name: 'userPublicId',
                in: 'path',
                required: true,
                description: 'The member\'s user public ID',
                schema: new OA\Schema(
                    type: 'string',
                    minLength: PublicId::LENGTH,
                    maxLength: PublicId::LENGTH,
                    pattern: PublicId::SCHEMA_PATTERN,
                ),
            ),
        ],
        responses: [
            new OA\Response(response: '204', description: 'The user is not a member of the party any more'),
            new OA\Response(
                response: '403',
                description: 'The caller is not a super admin',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(ref: ApiError::class),
                ),
            ),
            new OA\Response(
                response: '404',
                description: 'No party has the public ID, or no user has the user public ID',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(ref: ApiError::class),
                ),
            ),
        ],
    )]
    #[Route(
        '/{publicId}/members/{userPublicId}',
        name: 'remove_member',
        requirements: ['publicId' => PublicId::PATTERN, 'userPublicId' => PublicId::PATTERN],
        methods: ['DELETE'],
    )]
    #[CliCounterpart('app:party:member:remove')]
    public function removeMember(string $publicId, string $userPublicId, #[CurrentUser] AuthenticatedUserIdentityInterface $user): JsonResponse
    {
        $this->commandBus->dispatch(new RemovePartyMemberCommand(
            sessionId: PublicId::fromString($publicId) |> $this->oversight->partyId(...),
            actorUserId: Uuid::fromString($user->getId()),
            userPublicId: PublicId::fromString($userPublicId),
            byAdministrator: true,
        ));

        return $this->noContent();
    }
}
