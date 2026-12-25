<?php

declare(strict_types=1);

namespace App\Party\Interface\Controller;

use App\Auth\Application\Port\AuthenticatedUserIdentityInterface;
use App\Party\Application\Command\CreatePartySessionCommand;
use App\Party\Application\Command\DeclinePartyInvitationCommand;
use App\Party\Application\Command\EndPartySessionCommand;
use App\Party\Application\Command\JoinPartySessionCommand;
use App\Party\Application\Command\LeavePartySessionCommand;
use App\Party\Application\Command\PartyInput;
use App\Party\Application\Command\SettlePartyCommand;
use App\Party\Application\DTO\PartyMembership;
use App\Party\Application\DTO\PartyTurnResult;
use App\Party\Application\Port\PartyClockPortInterface;
use App\Party\Application\Port\PartyMemberPortInterface;
use App\Party\Application\Port\PartyMembershipReadPortInterface;
use App\Party\Application\Port\PartyPublicIdentityPortInterface;
use App\Party\Application\Port\PartySessionPortInterface;
use App\Party\Application\Service\PartyLinkPreviews;
use App\Party\Application\Service\PartyTimelines;
use App\Party\Interface\Request\CreatePartySessionRequest;
use App\Party\Interface\Request\JoinPartySessionRequest;
use App\Party\Interface\Request\PartyMediaReferenceInput;
use App\Party\Interface\Resource\PartyLinkPreviewResource;
use App\Party\Interface\Resource\PartyMemberResource;
use App\Party\Interface\Resource\PartyPendingInvitationResource;
use App\Party\Interface\Resource\PartySessionResource;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Interface\Controller\ApiResponsesTrait;
use App\Shared\Interface\DTO\ApiError;
use App\Shared\Interface\DTO\ValidationError;
use OpenApi\Spec as OA;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

#[OA\Tag(name: 'Party', description: 'Watch party session endpoints')]
#[Route('/api/party/sessions', name: 'party_session_')]
final class PartySessionController
{
    use ApiResponsesTrait;
    use PartyMembershipTrait;

    public function __construct(
        private readonly MessageBusInterface $commandBus,
        private readonly PartySessionPortInterface $sessionPort,
        private readonly PartyPublicIdentityPortInterface $identities,
        private readonly PartyMemberPortInterface $memberPort,
        private readonly PartyClockPortInterface $clock,
        private readonly PartyLinkPreviews $previews,
        private readonly PartyMembershipReadPortInterface $reads,
        private readonly PartyTimelines $timelines,
    ) {
    }

    /**
     * Unwrap the handler result from a command-bus Envelope.
     */
    private function unwrapResult(Envelope $envelope): mixed
    {
        $stamp = $envelope->last(HandledStamp::class);

        return $stamp?->getResult();
    }

    #[OA\Operation\Post(
        path: '/api/party/sessions/',
        summary: 'Start a party',
        description: 'Starts a watch party or a jam whose queue begins with the named item, cued as its current item, or with the caller\'s current playback, which plays at once from its position. The caller becomes its host and must see each item in their own libraries. The queue holds at most 500 items: an album adds its songs, a party started from an episode with no queue of its own adds the series\' following episodes, and what the caller cannot see of their current queue stays out. With `roomId` the party starts in the caller\'s party room, one party at a time: the people the room remembers join it without an invitation, and the room keeps its recap.',
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\MediaType(
                mediaType: 'application/json',
                schema: new OA\Schema(ref: CreatePartySessionRequest::class),
            ),
        ),
        responses: [
            new OA\Response(
                response: '201',
                description: 'Created; the whole party, with its members and queue',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(
                        type: 'object',
                        properties: [
                            'data' => new OA\Schema(ref: PartySessionResource::class),
                        ],
                    ),
                ),
            ),
            new OA\Response(
                response: '403',
                description: 'The named party room is not the caller\'s',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(ref: ApiError::class),
                ),
            ),
            new OA\Response(
                response: '404',
                description: 'The first item does not exist, or the caller cannot see it in their own libraries, or the named party room does not exist',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(ref: ApiError::class),
                ),
            ),
            new OA\Response(
                response: '409',
                description: 'Parties are switched off (`error.details.reason` `parties_switched_off`), the caller may not host (`party_may_not_host`), takes live part in another party, which they leave first (`party_in_another_party`), as many parties run as the server allows (`party_concurrent_limit`), or a party runs in the named room (`party_room_busy`)',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(ref: ApiError::class),
                ),
            ),
            new OA\Response(
                response: '422',
                description: 'Validation error, or an item of a kind the party does not play',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(ref: ValidationError::class),
                ),
            ),
        ],
    )]
    #[Route('/', name: 'create', methods: ['POST'])]
    public function create(#[MapRequestPayload] CreatePartySessionRequest $payload, #[CurrentUser] AuthenticatedUserIdentityInterface $user): JsonResponse
    {
        $playback = $payload->playback;
        $queue = $playback['queue'] ?? [];
        $envelope = $this->commandBus->dispatch(new CreatePartySessionCommand(
            hostUserId: Uuid::fromString($user->getId()),
            kind: PartyInput::kind($payload->kind),
            item: PartyMediaReferenceInput::reference($payload->item ?? $playback['current'] ?? []),
            queue: array_map(PartyMediaReferenceInput::reference(...), is_array($queue) ? array_values($queue) : []),
            position: $playback === null ? null : (float) $playback['position'],
            maxMembers: $payload->maxMembers,
            roomId: $payload->roomId === null ? null : PublicId::fromString($payload->roomId),
        ));

        $session = $this->unwrapResult($envelope);
        $members = $this->memberPort->findMembersBySession($session->getId());
        $party = $this->identities->session($session, $this->clock->now(), $members, Uuid::fromString($user->getId()));

        return $this->created(['data' => PartySessionResource::from($party)]);
    }

    #[OA\Operation\Get(
        path: '/api/party/sessions/',
        summary: 'List the caller\'s active party sessions',
        description: 'Lists only the active parties the caller hosts or has joined. The parties the caller is invited to but has not joined are listed by `GET /api/party/sessions/invitations`.',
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
                                items: new OA\Schema(ref: PartySessionResource::class),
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
    #[Route('/', name: 'index', methods: ['GET'])]
    public function index(#[CurrentUser] AuthenticatedUserIdentityInterface $user): JsonResponse
    {
        $sessions = $this->sessionPort->findActiveSessionsForMember(Uuid::fromString($user->getId()));
        $now = $this->clock->now();

        $views = [];
        foreach ($sessions as $session) {
            $views[] = $this->identities->session($session, $now);
        }

        return $views |> PartySessionResource::collection(...) |> $this->successResponse(...);
    }

    #[OA\Operation\Get(
        path: '/api/party/sessions/invitations',
        summary: 'List the caller\'s pending party invitations',
        description: 'The running parties whose host invited the caller and that the caller takes no live part in, newest invitation first, each with its host\'s display name and kind. Ended parties and withdrawn or declined invitations are left out.',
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
                                items: new OA\Schema(ref: PartyPendingInvitationResource::class),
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
    #[Route('/invitations', name: 'invitations', methods: ['GET'])]
    public function invitations(#[CurrentUser] AuthenticatedUserIdentityInterface $user): JsonResponse
    {
        return $this->reads->pendingInvitations(Uuid::fromString($user->getId()))
            |> PartyPendingInvitationResource::collection(...)
            |> $this->successResponse(...);
    }

    #[OA\Operation\Delete(
        path: '/api/party/sessions/invitations/{publicId}',
        summary: 'Decline the caller\'s invitation to a party',
        description: 'The party leaves the caller\'s pending invitations, and its host sees that they declined. The caller may still join from the party\'s link, which takes the decline back, and the host may invite them again. Declining twice, without an invitation, while taking part in the party or after it ended changes nothing.',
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
            new OA\Response(response: '204', description: 'The caller has no pending invitation to the party'),
            new OA\Response(
                response: '401',
                description: 'Not authenticated',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
            new OA\Response(
                response: '404',
                description: 'The session does not exist',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
        ],
    )]
    #[Route('/invitations/{publicId}', name: 'decline_invitation', requirements: ['publicId' => PublicId::PATTERN], methods: ['DELETE'])]
    public function declineInvitation(string $publicId, #[CurrentUser] AuthenticatedUserIdentityInterface $user): JsonResponse
    {
        $session = $this->sessionPort->findByPublicIdentifier($publicId);
        if ($session === null) {
            return $this->notFound();
        }

        $this->commandBus->dispatch(new DeclinePartyInvitationCommand($session->getId(), Uuid::fromString($user->getId())));

        return $this->noContent();
    }

    #[OA\Operation\Get(
        path: '/api/party/sessions/{publicId}/preview',
        summary: 'Preview a party from its link',
        description: 'Answers any signed-in user with the host\'s display name, the party\'s kind and where the caller stands with it: a live member, invited (join with `POST /api/party/sessions/{publicId}/join`), free to ask (`POST /api/party/sessions/{publicId}/requests/`), waiting for the host\'s answer, kept out by a decline or a removal, or the party has ended. Nothing else about the party is shown.',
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
                            'data' => new OA\Schema(ref: PartyLinkPreviewResource::class),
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
                response: '404',
                description: 'The session does not exist',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(ref: ApiError::class),
                ),
            ),
        ],
    )]
    #[Route('/{publicId}/preview', name: 'preview', methods: ['GET'])]
    public function preview(string $publicId, #[CurrentUser] AuthenticatedUserIdentityInterface $user): JsonResponse
    {
        $session = $this->sessionPort->findByPublicIdentifier($publicId);
        if ($session === null) {
            return $this->notFound();
        }

        // Observed without a turn, so a preview never waits for the party's row lock.
        $party = $this->timelines->observe($session->getId());

        return $this->previews->preview($party->session, Uuid::fromString($user->getId()), $party->observedAt)
            |> PartyLinkPreviewResource::from(...)
            |> $this->successResponse(...);
    }

    #[OA\Operation\Get(
        path: '/api/party/sessions/{publicId}',
        summary: 'Get a party session',
        description: 'Returns the session, its timeline and its members to the session\'s host and members only, after applying everything that fell due on the timeline. Live updates arrive over the application WebSocket: request a single-use ticket from `POST /api/ws/tickets`, upgrade at `/api/ws`, then send `party.join` with the session public ID as `sessionId` to enter its room.',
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
                            'data' => new OA\Schema(ref: PartySessionResource::class),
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
                response: '404',
                description: 'The session does not exist, or the caller is neither its host nor a member',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(ref: ApiError::class),
                ),
            ),
        ],
    )]
    #[Route('/{publicId}', name: 'show', methods: ['GET'])]
    public function show(string $publicId, #[CurrentUser] AuthenticatedUserIdentityInterface $user): JsonResponse
    {
        $session = $this->sessionPort->findByPublicIdentifier($publicId);
        if ($session === null || !$this->belongsTo($session->getId(), $user)) {
            return $this->notFound();
        }

        /** @var PartyTurnResult<mixed> $party */
        $party = $this->unwrapResult($this->commandBus->dispatch(new SettlePartyCommand($session->getId())));

        $view = $this->identities->session($party->session, $party->observedAt, $party->members, Uuid::fromString($user->getId()));

        return $this->successResponse(PartySessionResource::from($view));
    }

    #[OA\Operation\Post(
        path: '/api/party/sessions/{publicId}/join',
        summary: 'Join a party session',
        description: 'Only a member of the session and a user its host has invited may join. A member who joins again keeps their place, also when the session is full or parties are switched off, and with a `deviceId` the role of following device moves to that device. Anyone else is refused with the reason, checked in this order: the session has ended, a decline or a removal keeps them out, they hold no invitation, parties are switched off, the session is full, or they take live part in another party, which they leave first.',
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
        requestBody: new OA\RequestBody(
            required: false,
            content: new OA\MediaType(
                mediaType: 'application/json',
                schema: new OA\Schema(ref: JoinPartySessionRequest::class),
            ),
        ),
        responses: [
            new OA\Response(
                response: '200',
                description: 'Joined',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(
                        type: 'object',
                        properties: [
                            'data' => new OA\Schema(
                                type: 'object',
                                properties: [
                                    'publicId' => new OA\Schema(
                                        type: 'string',
                                        minLength: PublicId::LENGTH,
                                        maxLength: PublicId::LENGTH,
                                        pattern: PublicId::SCHEMA_PATTERN,
                                    ),
                                ],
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
                response: '404',
                description: 'The session does not exist',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(ref: ApiError::class),
                ),
            ),
            new OA\Response(
                response: '409',
                description: 'The session has ended (`error.details.reason` `party_ended`), or the caller is not a member of it yet and the host declined their request (`party_join_declined`) or removed them (`party_removed_by_host`), an administrator removed them (`party_removed_by_administrator`), they hold no invitation (`party_not_invited`), parties are switched off (`parties_switched_off`), the session is full (`party_full`) or they take live part in another party (`party_in_another_party`)',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(ref: ApiError::class),
                ),
            ),
            new OA\Response(
                response: '422',
                description: 'The request body is invalid',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(ref: ValidationError::class),
                ),
            ),
        ],
    )]
    #[Route('/{publicId}/join', name: 'join', methods: ['POST'])]
    public function join(
        string $publicId,
        #[CurrentUser] AuthenticatedUserIdentityInterface $user,
        #[MapRequestPayload] ?JoinPartySessionRequest $payload = null,
    ): JsonResponse {
        $session = $this->sessionPort->findByPublicIdentifier($publicId);
        if ($session === null) {
            return $this->notFound();
        }

        /** @var PartyMembership $membership */
        $membership = $this->unwrapResult($this->commandBus->dispatch(new JoinPartySessionCommand(
            userId: Uuid::fromString($user->getId()),
            sessionId: $session->getId(),
            deviceId: $payload?->deviceId,
        )));

        $member = $this->identities->member($membership->participant, $session, Uuid::fromString($user->getId()));

        return $this->successResponse(PartyMemberResource::from($member));
    }

    #[OA\Operation\Post(
        path: '/api/party/sessions/{publicId}/leave',
        summary: 'Leave a party session',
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
                description: 'Left',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(
                        type: 'object',
                        properties: [
                            'data' => new OA\Schema(
                                type: 'object',
                                properties: [
                                    'message' => new OA\Schema(type: 'string'),
                                ],
                            ),
                        ],
                    ),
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
    #[Route('/{publicId}/leave', name: 'leave', methods: ['POST'])]
    public function leave(string $publicId, #[CurrentUser] AuthenticatedUserIdentityInterface $user): JsonResponse
    {
        $session = $this->sessionPort->findByPublicIdentifier($publicId);
        if ($session === null || !$this->belongsTo($session->getId(), $user)) {
            return $this->notFound();
        }

        $this->commandBus->dispatch(new LeavePartySessionCommand(
            userId: Uuid::fromString($user->getId()),
            sessionId: $session->getId(),
        ));

        return $this->successResponse(['message' => 'Left session.']);
    }

    #[OA\Operation\Delete(
        path: '/api/party/sessions/{publicId}',
        summary: 'End a party session (host only)',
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
                description: 'Ended',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(
                        type: 'object',
                        properties: [
                            'data' => new OA\Schema(
                                type: 'object',
                                properties: [
                                    'message' => new OA\Schema(type: 'string'),
                                ],
                            ),
                        ],
                    ),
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
    #[Route('/{publicId}', name: 'end', methods: ['DELETE'])]
    public function end(string $publicId, #[CurrentUser] AuthenticatedUserIdentityInterface $user): JsonResponse
    {
        $session = $this->sessionPort->findByPublicIdentifier($publicId);
        if ($session === null || !$this->belongsTo($session->getId(), $user)) {
            return $this->notFound();
        }

        $this->commandBus->dispatch(new EndPartySessionCommand(
            sessionId: $session->getId(),
            userId: Uuid::fromString($user->getId()),
        ));

        return $this->successResponse(['message' => 'Session ended.']);
    }
}
