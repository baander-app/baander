<?php

declare(strict_types=1);

namespace App\Party\Interface\Controller;

use App\Auth\Application\Port\AuthenticatedUserIdentityInterface;
use App\Party\Application\Command\CreatePartySessionCommand;
use App\Party\Application\Command\EndPartySessionCommand;
use App\Party\Application\Command\JoinPartySessionCommand;
use App\Party\Application\Command\LeavePartySessionCommand;
use App\Party\Application\Command\PartyInput;
use App\Party\Application\Command\SettlePartyCommand;
use App\Party\Application\DTO\PartyMembership;
use App\Party\Application\DTO\PartyTurnResult;
use App\Party\Application\Port\PartyClockPortInterface;
use App\Party\Application\Port\PartyMemberPortInterface;
use App\Party\Application\Port\PartyPublicIdentityPortInterface;
use App\Party\Application\Port\PartySessionPortInterface;
use App\Party\Interface\Request\CreatePartySessionRequest;
use App\Party\Interface\Request\PartyMediaReferenceInput;
use App\Party\Interface\Resource\PartyMemberResource;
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
        description: 'Starts a watch party or a jam whose queue begins with the named item, cued as its current item, or with the caller\'s current playback, which plays at once from its position. The caller becomes its host and must see each item in their own libraries. The queue holds at most 500 items: an album adds its songs, a party started from an episode with no queue of its own adds the series\' following episodes, and what the caller cannot see of their current queue stays out.',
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
                response: '404',
                description: 'The first item does not exist, or the caller cannot see it in their own libraries',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(ref: ApiError::class),
                ),
            ),
            new OA\Response(
                response: '409',
                description: 'Parties are switched off (`error.details.reason` `parties_switched_off`), the caller may not host (`party_may_not_host`), or as many parties run as the server allows (`party_concurrent_limit`)',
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
        ));

        $session = $this->unwrapResult($envelope);
        $members = $this->memberPort->findMembersBySession($session->getId());

        return $this->created(['data' => PartySessionResource::from($this->identities->session($session, $this->clock->now(), $members))]);
    }

    #[OA\Operation\Get(
        path: '/api/party/sessions/',
        summary: 'List the caller\'s active party sessions',
        description: 'Lists only the active parties the caller hosts or has joined. A party\'s host invites the users who may join it; an invited user finds the party here once they have joined.',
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

        return $this->successResponse(PartySessionResource::from($this->identities->session($party->session, $party->observedAt, $party->members)));
    }

    #[OA\Operation\Post(
        path: '/api/party/sessions/{publicId}/join',
        summary: 'Join a party session',
        description: 'Only a member of the session and a user its host has invited may join. A member who joins again keeps their place, also when the session is full or parties are switched off. Every other caller gets the answer an unknown session gets.',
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
                description: 'The session does not exist, or the caller is neither a member of it nor invited to it',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(ref: ApiError::class),
                ),
            ),
            new OA\Response(
                response: '409',
                description: 'The session has ended (`error.details.reason` `party_ended`), or the caller is not a member of it yet and parties are switched off (`parties_switched_off`) or the session is full (`party_full`)',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(ref: ApiError::class),
                ),
            ),
        ],
    )]
    #[Route('/{publicId}/join', name: 'join', methods: ['POST'])]
    public function join(string $publicId, #[CurrentUser] AuthenticatedUserIdentityInterface $user): JsonResponse
    {
        $session = $this->sessionPort->findByPublicIdentifier($publicId);
        if ($session === null) {
            return $this->notFound();
        }

        /** @var PartyMembership $membership */
        $membership = $this->unwrapResult($this->commandBus->dispatch(new JoinPartySessionCommand(
            userId: Uuid::fromString($user->getId()),
            sessionId: $session->getId(),
        )));

        return $this->successResponse(PartyMemberResource::from($this->identities->member($membership->participant, $session)));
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
