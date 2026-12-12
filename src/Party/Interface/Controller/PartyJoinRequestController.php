<?php

declare(strict_types=1);

namespace App\Party\Interface\Controller;

use App\Auth\Application\Port\AuthenticatedUserIdentityInterface;
use App\Party\Application\Command\AnswerJoinRequestCommand;
use App\Party\Application\Command\AskToJoinPartyCommand;
use App\Party\Application\Command\CancelJoinRequestCommand;
use App\Party\Application\Port\PartyClockPortInterface;
use App\Party\Application\Port\PartyMemberPortInterface;
use App\Party\Application\Port\PartyMembershipReadPortInterface;
use App\Party\Application\Port\PartySessionPortInterface;
use App\Party\Application\Service\PartyLinkPreviews;
use App\Party\Interface\Resource\PartyJoinRequestResource;
use App\Party\Interface\Resource\PartyLinkPreviewResource;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Interface\Controller\ApiResponsesTrait;
use App\Shared\Interface\DTO\ApiError;
use OpenApi\Spec as OA;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * Requests to join a party from users without an invitation. Asking and withdrawing are open to
 * any signed-in user who has the party's link; the list and the answers belong to the host, and
 * a caller who is not a member is answered as for a party that does not exist.
 */
#[OA\Tag(name: 'Party', description: 'Watch party session endpoints')]
#[Route('/api/party/sessions/{publicId}/requests', name: 'party_join_request_')]
final class PartyJoinRequestController
{
    use ApiResponsesTrait;
    use PartyMembershipTrait;

    public function __construct(
        private readonly MessageBusInterface $commandBus,
        private readonly PartySessionPortInterface $sessionPort,
        private readonly PartyMemberPortInterface $memberPort,
        private readonly PartyMembershipReadPortInterface $reads,
        private readonly PartyLinkPreviews $previews,
        private readonly PartyClockPortInterface $clock,
    ) {
    }

    #[OA\Operation\Post(
        path: '/api/party/sessions/{publicId}/requests/',
        summary: 'Ask the host to let the caller into a party',
        description: 'Sends the host a request to join, which lapses after 15 minutes. A pending request stays as it is; a live member or an invited caller has no need to ask and makes no request. Answers the link preview as it stands after the request.',
        parameters: [
            new OA\Parameter(
                name: 'publicId',
                in: 'path',
                description: 'Party session public ID',
                required: true,
                schema: new OA\Schema(type: 'string', minLength: PublicId::LENGTH, maxLength: PublicId::LENGTH, pattern: PublicId::SCHEMA_PATTERN),
            ),
        ],
        responses: [
            new OA\Response(
                response: '200',
                description: 'The link preview, with the status `requested`, or `member` or `invited` for a caller who needs no request',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(
                        type: 'object',
                        properties: [
                            'data' => new OA\Schema(ref: PartyLinkPreviewResource::class),
                        ],
                    ),
                ),
            ),
            new OA\Response(response: '401', description: 'Not authenticated', content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class))),
            new OA\Response(response: '404', description: 'The session does not exist', content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class))),
            new OA\Response(
                response: '409',
                description: 'The session has ended (`error.details.reason` `party_ended`), the host declined the caller\'s request (`party_join_declined`) or removed them (`party_removed_by_host`), an administrator removed them (`party_removed_by_administrator`), or parties are switched off (`parties_switched_off`)',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
        ],
    )]
    #[Route('/', name: 'ask', methods: ['POST'])]
    public function ask(string $publicId, #[CurrentUser] AuthenticatedUserIdentityInterface $user): JsonResponse
    {
        $session = $this->sessionPort->findByPublicIdentifier($publicId);
        if ($session === null) {
            return $this->notFound();
        }

        $userId = Uuid::fromString($user->getId());
        $this->commandBus->dispatch(new AskToJoinPartyCommand($session->getId(), $userId));
        $session = $this->sessionPort->findByUuid($session->getId()) ?? $session;

        return $this->previews->preview($session, $userId, $this->clock->now())
            |> PartyLinkPreviewResource::from(...)
            |> $this->successResponse(...);
    }

    #[OA\Operation\Delete(
        path: '/api/party/sessions/{publicId}/requests/me',
        summary: 'Withdraw the caller\'s request to join a party',
        description: 'Withdrawing a request that is no longer pending, or none, changes nothing.',
        parameters: [
            new OA\Parameter(
                name: 'publicId',
                in: 'path',
                description: 'Party session public ID',
                required: true,
                schema: new OA\Schema(type: 'string', minLength: PublicId::LENGTH, maxLength: PublicId::LENGTH, pattern: PublicId::SCHEMA_PATTERN),
            ),
        ],
        responses: [
            new OA\Response(response: '204', description: 'The caller has no pending request'),
            new OA\Response(response: '401', description: 'Not authenticated', content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class))),
            new OA\Response(response: '404', description: 'The session does not exist', content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class))),
        ],
    )]
    #[Route('/me', name: 'cancel', methods: ['DELETE'])]
    public function cancel(string $publicId, #[CurrentUser] AuthenticatedUserIdentityInterface $user): JsonResponse
    {
        $session = $this->sessionPort->findByPublicIdentifier($publicId);
        if ($session === null) {
            return $this->notFound();
        }

        $this->commandBus->dispatch(new CancelJoinRequestCommand($session->getId(), Uuid::fromString($user->getId())));

        return $this->noContent();
    }

    #[OA\Operation\Get(
        path: '/api/party/sessions/{publicId}/requests/',
        summary: 'List the pending requests to join a party (host only)',
        description: 'The requests that have not lapsed, oldest first. An ended party has none.',
        parameters: [
            new OA\Parameter(
                name: 'publicId',
                in: 'path',
                description: 'Party session public ID',
                required: true,
                schema: new OA\Schema(type: 'string', minLength: PublicId::LENGTH, maxLength: PublicId::LENGTH, pattern: PublicId::SCHEMA_PATTERN),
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
                            'data' => new OA\Schema(type: 'array', items: new OA\Schema(ref: PartyJoinRequestResource::class)),
                        ],
                    ),
                ),
            ),
            new OA\Response(response: '401', description: 'Not authenticated', content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class))),
            new OA\Response(response: '403', description: 'The caller is a member of the session but not its host', content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class))),
            new OA\Response(response: '404', description: 'The session does not exist, or the caller is neither its host nor a member', content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class))),
        ],
    )]
    #[Route('/', name: 'index', methods: ['GET'])]
    public function index(string $publicId, #[CurrentUser] AuthenticatedUserIdentityInterface $user): JsonResponse
    {
        $session = $this->sessionPort->findByPublicIdentifier($publicId);
        if ($session === null || !$this->belongsTo($session->getId(), $user)) {
            return $this->notFound();
        }
        if (!$session->isHostedBy(Uuid::fromString($user->getId()))) {
            throw new AccessDeniedException('Only the host may answer requests to join.');
        }

        $requests = $session->isActive() ? $this->reads->pendingRequests($session->getId(), $this->clock->now()) : [];

        return $requests |> PartyJoinRequestResource::collection(...) |> $this->successResponse(...);
    }

    #[OA\Operation\Post(
        path: '/api/party/sessions/{publicId}/requests/{userPublicId}/admit',
        summary: 'Admit a request to join a party (host only)',
        description: 'Invites the requester, who is told at once and receives a Party notification; they join from the link.',
        parameters: [
            new OA\Parameter(
                name: 'publicId',
                in: 'path',
                description: 'Party session public ID',
                required: true,
                schema: new OA\Schema(type: 'string', minLength: PublicId::LENGTH, maxLength: PublicId::LENGTH, pattern: PublicId::SCHEMA_PATTERN),
            ),
            new OA\Parameter(
                name: 'userPublicId',
                in: 'path',
                description: 'The requester\'s user public ID',
                required: true,
                schema: new OA\Schema(type: 'string', minLength: PublicId::LENGTH, maxLength: PublicId::LENGTH, pattern: PublicId::SCHEMA_PATTERN),
            ),
        ],
        responses: [
            new OA\Response(response: '204', description: 'The requester is invited'),
            new OA\Response(response: '401', description: 'Not authenticated', content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class))),
            new OA\Response(response: '403', description: 'The caller is a member of the session but not its host', content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class))),
            new OA\Response(response: '404', description: 'The session does not exist, or the caller is neither its host nor a member; for the host, no user has the public ID or their request is not pending', content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class))),
            new OA\Response(
                response: '409',
                description: 'The session has ended (`error.details.reason` `party_ended`) or is full (`party_full`)',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
        ],
    )]
    #[Route('/{userPublicId}/admit', name: 'admit', requirements: ['userPublicId' => PublicId::PATTERN], methods: ['POST'])]
    public function admit(string $publicId, string $userPublicId, #[CurrentUser] AuthenticatedUserIdentityInterface $user): JsonResponse
    {
        return $this->answer($publicId, $userPublicId, $user, admit: true);
    }

    #[OA\Operation\Post(
        path: '/api/party/sessions/{publicId}/requests/{userPublicId}/decline',
        summary: 'Decline a request to join a party (host only)',
        description: 'The requester is told at once and cannot ask again in this party until the host invites them by name.',
        parameters: [
            new OA\Parameter(
                name: 'publicId',
                in: 'path',
                description: 'Party session public ID',
                required: true,
                schema: new OA\Schema(type: 'string', minLength: PublicId::LENGTH, maxLength: PublicId::LENGTH, pattern: PublicId::SCHEMA_PATTERN),
            ),
            new OA\Parameter(
                name: 'userPublicId',
                in: 'path',
                description: 'The requester\'s user public ID',
                required: true,
                schema: new OA\Schema(type: 'string', minLength: PublicId::LENGTH, maxLength: PublicId::LENGTH, pattern: PublicId::SCHEMA_PATTERN),
            ),
        ],
        responses: [
            new OA\Response(response: '204', description: 'The request is declined'),
            new OA\Response(response: '401', description: 'Not authenticated', content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class))),
            new OA\Response(response: '403', description: 'The caller is a member of the session but not its host', content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class))),
            new OA\Response(response: '404', description: 'The session does not exist, or the caller is neither its host nor a member; for the host, no user has the public ID or their request is not pending', content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class))),
            new OA\Response(
                response: '409',
                description: 'The session has ended (`error.details.reason` `party_ended`)',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
        ],
    )]
    #[Route('/{userPublicId}/decline', name: 'decline', requirements: ['userPublicId' => PublicId::PATTERN], methods: ['POST'])]
    public function decline(string $publicId, string $userPublicId, #[CurrentUser] AuthenticatedUserIdentityInterface $user): JsonResponse
    {
        return $this->answer($publicId, $userPublicId, $user, admit: false);
    }

    private function answer(string $publicId, string $userPublicId, AuthenticatedUserIdentityInterface $user, bool $admit): JsonResponse
    {
        $session = $this->sessionPort->findByPublicIdentifier($publicId);
        if ($session === null || !$this->belongsTo($session->getId(), $user)) {
            return $this->notFound();
        }

        $this->commandBus->dispatch(new AnswerJoinRequestCommand(
            sessionId: $session->getId(),
            hostUserId: Uuid::fromString($user->getId()),
            userPublicId: PublicId::fromString($userPublicId),
            admit: $admit,
        ));

        return $this->noContent();
    }
}
