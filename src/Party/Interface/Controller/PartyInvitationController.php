<?php

declare(strict_types=1);

namespace App\Party\Interface\Controller;

use App\Auth\Application\Port\AuthenticatedUserIdentityInterface;
use App\Party\Application\Command\InvitePartyMemberCommand;
use App\Party\Application\Command\RevokePartyInvitationCommand;
use App\Party\Application\Port\PartyMemberPortInterface;
use App\Party\Application\Port\PartyMembershipReadPortInterface;
use App\Party\Application\Port\PartySessionPortInterface;
use App\Party\Interface\Resource\PartyInvitationResource;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Interface\Controller\ApiResponsesTrait;
use App\Shared\Interface\DTO\ApiError;
use OpenApi\Spec as OA;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * The invitations of a party, which its host manages.
 *
 * Every route first answers a caller who is not a live participant as it answers for a party that does
 * not exist. Whether a member is the host is decided after that: by the handlers under the
 * party's row lock for an invite and a revoke, and here for the list.
 */
#[OA\Tag(name: 'Party', description: 'Watch party session endpoints')]
#[Route('/api/party/sessions/{publicId}/invitations', name: 'party_invitation_')]
final class PartyInvitationController
{
    use ApiResponsesTrait;
    use PartyMembershipTrait;

    public function __construct(
        private readonly Security $security,
        private readonly MessageBusInterface $commandBus,
        private readonly PartySessionPortInterface $sessionPort,
        private readonly PartyMemberPortInterface $memberPort,
        private readonly PartyMembershipReadPortInterface $reads,
    ) {
    }

    #[OA\Operation\Get(
        path: '/api/party/sessions/{publicId}/invitations/',
        summary: 'List the invitations of a party session',
        description: 'Only the host may list the invitations: who was invited, who declined and who takes part. They are ordered oldest first.',
        parameters: [
            new OA\Parameter(
                name: 'publicId',
                in: 'path',
                description: 'Party session public ID',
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
                description: 'The invitations, oldest first',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(
                        type: 'object',
                        properties: [
                            'data' => new OA\Schema(
                                type: 'array',
                                items: new OA\Schema(ref: PartyInvitationResource::class),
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
            new OA\Response(
                response: '403',
                description: 'The caller is a member of the session but not its host',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(ref: ApiError::class),
                ),
            ),
            new OA\Response(
                response: '404',
                description: 'The session does not exist, or the caller is neither its host nor a member',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(ref: ApiError::class),
                ),
            ),
        ],
    )]
    #[Route('/', name: 'index', methods: ['GET'])]
    public function index(string $publicId): JsonResponse
    {
        $user = $this->security->getUser();
        if (!$user instanceof AuthenticatedUserIdentityInterface) {
            return $this->unauthorized();
        }

        $session = $this->sessionPort->findByPublicIdentifier($publicId);
        if ($session === null || !$this->belongsTo($session->getId(), $user)) {
            return $this->notFound();
        }

        if (!$session->isHostedBy(Uuid::fromString($user->getId()))) {
            throw new AccessDeniedException('Only the host may manage the party\'s invitations.');
        }

        return $this->reads->invitations($session->getId())
            |> PartyInvitationResource::collection(...)
            |> $this->successResponse(...);
    }

    #[OA\Operation\Put(
        path: '/api/party/sessions/{publicId}/invitations/{userPublicId}',
        summary: 'Invite a user to a party session',
        description: 'Only the host may invite. Inviting a user who is invited already changes nothing, unless they declined: then the invitation is a new one. A party holds at most 200 invitations. The invitation lifts a decline or a removal the host made and admits the user\'s pending request to join; a user an administrator removed stays out. A new invitation to a running party sends the user a Party notification.',
        parameters: [
            new OA\Parameter(
                name: 'publicId',
                in: 'path',
                description: 'Party session public ID',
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
                description: "The invited user's public ID",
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
            new OA\Response(response: '204', description: 'The user is invited'),
            new OA\Response(
                response: '401',
                description: 'Not authenticated',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(ref: ApiError::class),
                ),
            ),
            new OA\Response(
                response: '403',
                description: 'The caller is a member of the session but not its host',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(ref: ApiError::class),
                ),
            ),
            new OA\Response(
                response: '404',
                description: 'The session does not exist, or the caller is neither its host nor a member; for the host, no user has the public ID',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(ref: ApiError::class),
                ),
            ),
            new OA\Response(
                response: '409',
                description: 'An administrator removed the user from the party (`error.details.reason` `party_invitee_removed_by_administrator`), or the party holds 200 invitations and the user neither holds one nor asked to join (`party_invitations_full`)',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(ref: ApiError::class),
                ),
            ),
            new OA\Response(
                response: '422',
                description: 'The host named themself',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(ref: ApiError::class),
                ),
            ),
        ],
    )]
    #[Route('/{userPublicId}', name: 'invite', requirements: ['userPublicId' => PublicId::PATTERN], methods: ['PUT'])]
    public function invite(string $publicId, string $userPublicId): JsonResponse
    {
        $user = $this->security->getUser();
        if (!$user instanceof AuthenticatedUserIdentityInterface) {
            return $this->unauthorized();
        }

        $session = $this->sessionPort->findByPublicIdentifier($publicId);
        if ($session === null || !$this->belongsTo($session->getId(), $user)) {
            return $this->notFound();
        }

        $this->commandBus->dispatch(new InvitePartyMemberCommand(
            sessionId: $session->getId(),
            hostUserId: Uuid::fromString($user->getId()),
            userPublicId: PublicId::fromString($userPublicId),
        ));

        return $this->noContent();
    }

    #[OA\Operation\Delete(
        path: '/api/party/sessions/{publicId}/invitations/{userPublicId}',
        summary: "Revoke a user's invitation to a party session",
        description: 'Only the host may revoke. For a user who has not joined, the invitation is withdrawn and nothing else: they may still ask to join. A member is removed, as by `DELETE /api/party/sessions/{publicId}/members/{userPublicId}`: their participation ends and they stay out until the host invites them again. Revoking a user who is neither invited nor a member changes nothing. With `unlessJoined` a member stays: the request is refused and changes nothing.',
        parameters: [
            new OA\Parameter(
                name: 'publicId',
                in: 'path',
                description: 'Party session public ID',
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
                description: "The revoked user's public ID",
                required: true,
                schema: new OA\Schema(
                    type: 'string',
                    minLength: PublicId::LENGTH,
                    maxLength: PublicId::LENGTH,
                    pattern: PublicId::SCHEMA_PATTERN,
                ),
            ),
            new OA\Parameter(
                name: 'unlessJoined',
                in: 'query',
                description: 'Withdraw the invitation only of a user who is not a member of the party',
                required: false,
                schema: new OA\Schema(type: 'boolean', default: false),
            ),
        ],
        responses: [
            new OA\Response(response: '204', description: 'The user is neither invited nor a member any more'),
            new OA\Response(
                response: '409',
                description: 'With `unlessJoined`, the user has joined the party (`error.details.reason` `party_invitee_joined`)',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(ref: ApiError::class),
                ),
            ),
            new OA\Response(
                response: '401',
                description: 'Not authenticated',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(ref: ApiError::class),
                ),
            ),
            new OA\Response(
                response: '403',
                description: 'The caller is a member of the session but not its host',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(ref: ApiError::class),
                ),
            ),
            new OA\Response(
                response: '404',
                description: 'The session does not exist, or the caller is neither its host nor a member; for the host, no user has the public ID',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(ref: ApiError::class),
                ),
            ),
            new OA\Response(
                response: '422',
                description: 'The host named themself',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(ref: ApiError::class),
                ),
            ),
        ],
    )]
    #[Route('/{userPublicId}', name: 'revoke', requirements: ['userPublicId' => PublicId::PATTERN], methods: ['DELETE'])]
    public function revoke(string $publicId, string $userPublicId, Request $request): JsonResponse
    {
        $user = $this->security->getUser();
        if (!$user instanceof AuthenticatedUserIdentityInterface) {
            return $this->unauthorized();
        }

        $session = $this->sessionPort->findByPublicIdentifier($publicId);
        if ($session === null || !$this->belongsTo($session->getId(), $user)) {
            return $this->notFound();
        }

        $this->commandBus->dispatch(new RevokePartyInvitationCommand(
            sessionId: $session->getId(),
            hostUserId: Uuid::fromString($user->getId()),
            userPublicId: PublicId::fromString($userPublicId),
            unlessJoined: $request->query->getBoolean('unlessJoined'),
        ));

        return $this->noContent();
    }
}
