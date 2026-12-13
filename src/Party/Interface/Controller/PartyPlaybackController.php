<?php

declare(strict_types=1);

namespace App\Party\Interface\Controller;

use App\Auth\Application\Port\AuthenticatedUserIdentityInterface;
use App\Party\Application\Command\ReportPartyPlaybackCommand;
use App\Party\Application\Command\SteerPartyCommand;
use App\Party\Application\DTO\PartyTurnResult;
use App\Party\Application\Port\PartyClockPortInterface;
use App\Party\Application\Port\PartyMemberPortInterface;
use App\Party\Application\Port\PartyPublicIdentityPortInterface;
use App\Party\Application\Port\PartySessionPortInterface;
use App\Party\Interface\Request\PartyStepRequest;
use App\Party\Interface\Request\ReportPartyPlaybackRequest;
use App\Party\Interface\Request\SteerPartyRequest;
use App\Party\Interface\Resource\PartySessionResource;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Interface\Controller\ApiResponsesTrait;
use App\Shared\Interface\DTO\ApiError;
use App\Shared\Interface\DTO\ValidationError;
use Closure;
use OpenApi\Spec as OA;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * The party timeline over HTTP, for clients without the application WebSocket: the same
 * commands, reports and clock sample as the socket's `party.command`, `party.step`,
 * `party.return`, `party.report` and `party.time`, through the same handlers, so a request ID
 * replays and a refusal carries its code alike on both.
 */
#[OA\Tag(name: 'Party', description: 'Watch party session endpoints')]
#[Route('/api/party', name: 'party_playback_')]
final class PartyPlaybackController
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

    #[OA\Operation\Post(
        path: '/api/party/sessions/{publicId}/commands',
        summary: 'Steer the party timeline',
        description: 'Plays, pauses, seeks, skips, starts the next item, cancels the countdown, or changes whether everyone controls playback or the party waits for everyone. A play, pause or seek from a member without control steps that member out and leaves the party as it was. Commands to one party apply one after another, and the last accepted wins.',
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\MediaType(mediaType: 'application/json', schema: new OA\Schema(ref: SteerPartyRequest::class)),
        ),
        parameters: [
            new OA\Parameter(
                name: 'publicId',
                in: 'path',
                required: true,
                schema: new OA\Schema(type: 'string', minLength: PublicId::LENGTH, maxLength: PublicId::LENGTH, pattern: PublicId::SCHEMA_PATTERN),
            ),
        ],
        responses: [
            new OA\Response(
                response: '200',
                description: 'The command was accepted, now or when its request ID was first used',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(
                        type: 'object',
                        properties: [
                            'data' => new OA\Schema(
                                type: 'object',
                                properties: [
                                    'requestId' => new OA\Schema(type: 'string', format: 'uuid'),
                                    'revision' => new OA\Schema(description: 'The party revision the command produced', type: 'integer', minimum: 0),
                                    'party' => new OA\Schema(ref: PartySessionResource::class),
                                ],
                                required: ['requestId', 'revision', 'party'],
                            ),
                        ],
                    ),
                ),
            ),
            new OA\Response(response: '403', description: 'The action needs control of playback, or the host role, which the caller lacks', content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class))),
            new OA\Response(response: '401', description: 'Not authenticated', content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class))),
            new OA\Response(response: '404', description: 'The session does not exist, or the caller takes no part in it', content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class))),
            new OA\Response(response: '409', description: 'The party has ended (`error.details.reason` `party_ended`)', content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class))),
            new OA\Response(response: '422', description: 'Validation error', content: new OA\MediaType\Json(schema: new OA\Schema(ref: ValidationError::class))),
        ],
    )]
    #[Route('/sessions/{publicId}/commands', name: 'command', methods: ['POST'])]
    public function command(string $publicId, #[MapRequestPayload] SteerPartyRequest $payload, #[CurrentUser] AuthenticatedUserIdentityInterface $user): JsonResponse
    {
        return $this->steer(
            $publicId,
            $user,
            static fn (Uuid $sessionId, Uuid $userId): SteerPartyCommand => SteerPartyCommand::fromInput($sessionId, $userId, $payload->requestId, $payload->action, $payload->position, $payload->enabled),
        );
    }

    #[OA\Operation\Post(
        path: '/api/party/sessions/{publicId}/step-out',
        summary: 'Step out of the party timeline',
        description: 'The caller plays on their own from now on: the party neither moves their playback nor waits for them, until they return or the party moves to another item.',
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\MediaType(mediaType: 'application/json', schema: new OA\Schema(ref: PartyStepRequest::class)),
        ),
        parameters: [
            new OA\Parameter(
                name: 'publicId',
                in: 'path',
                required: true,
                schema: new OA\Schema(type: 'string', minLength: PublicId::LENGTH, maxLength: PublicId::LENGTH, pattern: PublicId::SCHEMA_PATTERN),
            ),
        ],
        responses: [
            new OA\Response(
                response: '200',
                description: 'The command was accepted, now or when its request ID was first used',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(
                        type: 'object',
                        properties: [
                            'data' => new OA\Schema(
                                type: 'object',
                                properties: [
                                    'requestId' => new OA\Schema(type: 'string', format: 'uuid'),
                                    'revision' => new OA\Schema(description: 'The party revision the command produced', type: 'integer', minimum: 0),
                                    'party' => new OA\Schema(ref: PartySessionResource::class),
                                ],
                                required: ['requestId', 'revision', 'party'],
                            ),
                        ],
                    ),
                ),
            ),
            new OA\Response(response: '403', description: 'The action needs control of playback, or the host role, which the caller lacks', content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class))),
            new OA\Response(response: '401', description: 'Not authenticated', content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class))),
            new OA\Response(response: '404', description: 'The session does not exist, or the caller takes no part in it', content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class))),
            new OA\Response(response: '409', description: 'The party has ended (`error.details.reason` `party_ended`)', content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class))),
            new OA\Response(response: '422', description: 'Validation error', content: new OA\MediaType\Json(schema: new OA\Schema(ref: ValidationError::class))),
        ],
    )]
    #[Route('/sessions/{publicId}/step-out', name: 'step_out', methods: ['POST'])]
    public function stepOut(string $publicId, #[MapRequestPayload] PartyStepRequest $payload, #[CurrentUser] AuthenticatedUserIdentityInterface $user): JsonResponse
    {
        return $this->steer($publicId, $user, static fn (Uuid $sessionId, Uuid $userId): SteerPartyCommand => SteerPartyCommand::stepOut($sessionId, $userId, $payload->requestId));
    }

    #[OA\Operation\Post(
        path: '/api/party/sessions/{publicId}/return',
        summary: 'Return to the party timeline',
        description: 'A member who stepped out follows the party\'s live position again.',
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\MediaType(mediaType: 'application/json', schema: new OA\Schema(ref: PartyStepRequest::class)),
        ),
        parameters: [
            new OA\Parameter(
                name: 'publicId',
                in: 'path',
                required: true,
                schema: new OA\Schema(type: 'string', minLength: PublicId::LENGTH, maxLength: PublicId::LENGTH, pattern: PublicId::SCHEMA_PATTERN),
            ),
        ],
        responses: [
            new OA\Response(
                response: '200',
                description: 'The command was accepted, now or when its request ID was first used',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(
                        type: 'object',
                        properties: [
                            'data' => new OA\Schema(
                                type: 'object',
                                properties: [
                                    'requestId' => new OA\Schema(type: 'string', format: 'uuid'),
                                    'revision' => new OA\Schema(description: 'The party revision the command produced', type: 'integer', minimum: 0),
                                    'party' => new OA\Schema(ref: PartySessionResource::class),
                                ],
                                required: ['requestId', 'revision', 'party'],
                            ),
                        ],
                    ),
                ),
            ),
            new OA\Response(response: '403', description: 'The action needs control of playback, or the host role, which the caller lacks', content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class))),
            new OA\Response(response: '401', description: 'Not authenticated', content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class))),
            new OA\Response(response: '404', description: 'The session does not exist, or the caller takes no part in it', content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class))),
            new OA\Response(response: '409', description: 'The party has ended (`error.details.reason` `party_ended`)', content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class))),
            new OA\Response(response: '422', description: 'Validation error', content: new OA\MediaType\Json(schema: new OA\Schema(ref: ValidationError::class))),
        ],
    )]
    #[Route('/sessions/{publicId}/return', name: 'return', methods: ['POST'])]
    public function return(string $publicId, #[MapRequestPayload] PartyStepRequest $payload, #[CurrentUser] AuthenticatedUserIdentityInterface $user): JsonResponse
    {
        return $this->steer($publicId, $user, static fn (Uuid $sessionId, Uuid $userId): SteerPartyCommand => SteerPartyCommand::returnToParty($sessionId, $userId, $payload->requestId));
    }

    #[OA\Operation\Post(
        path: '/api/party/sessions/{publicId}/reports',
        summary: 'Report how the caller\'s player follows the party',
        description: 'Players report every 2 s. A report from the caller\'s following device keeps them present for 60 s and records their sync health; one about the current item can mark it loaded, end an item without a catalogue length, or, while the party waits for everyone, hold it while the player buffers.',
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\MediaType(mediaType: 'application/json', schema: new OA\Schema(ref: ReportPartyPlaybackRequest::class)),
        ),
        parameters: [
            new OA\Parameter(
                name: 'publicId',
                in: 'path',
                required: true,
                schema: new OA\Schema(type: 'string', minLength: PublicId::LENGTH, maxLength: PublicId::LENGTH, pattern: PublicId::SCHEMA_PATTERN),
            ),
        ],
        responses: [
            new OA\Response(
                response: '200',
                description: 'The party after the report',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(
                        type: 'object',
                        properties: ['data' => new OA\Schema(ref: PartySessionResource::class)],
                    ),
                ),
            ),
            new OA\Response(response: '401', description: 'Not authenticated', content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class))),
            new OA\Response(response: '404', description: 'The session does not exist, or the caller takes no part in it', content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class))),
            new OA\Response(response: '409', description: 'The party has ended (`error.details.reason` `party_ended`)', content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class))),
            new OA\Response(response: '422', description: 'Validation error', content: new OA\MediaType\Json(schema: new OA\Schema(ref: ValidationError::class))),
        ],
    )]
    #[Route('/sessions/{publicId}/reports', name: 'report', methods: ['POST'])]
    public function report(string $publicId, #[MapRequestPayload] ReportPartyPlaybackRequest $payload, #[CurrentUser] AuthenticatedUserIdentityInterface $user): JsonResponse
    {
        $session = $this->sessionPort->findByPublicIdentifier($publicId);
        if ($session === null || !$this->belongsTo($session->getId(), $user)) {
            return $this->notFound();
        }

        $result = $this->dispatch(ReportPartyPlaybackCommand::fromInput(
            sessionId: $session->getId(),
            userId: Uuid::fromString($user->getId()),
            deviceId: $payload->deviceId,
            itemId: $payload->itemId,
            health: $payload->health,
            position: $payload->position,
            drift: $payload->drift,
            loaded: $payload->loaded,
            ended: $payload->ended,
        ));

        return $this->successResponse($this->party($result, $user));
    }

    #[OA\Operation\Get(
        path: '/api/party/time',
        summary: 'Sample the party clock',
        description: 'The server instant on the clock of every party\'s `anchorAt`, for a client to measure its offset from the party timeline.',
        responses: [
            new OA\Response(
                response: '200',
                description: 'The server instant',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(
                        type: 'object',
                        properties: [
                            'data' => new OA\Schema(
                                type: 'object',
                                properties: ['serverTime' => new OA\Schema(type: 'string', format: 'date-time')],
                                required: ['serverTime'],
                            ),
                        ],
                    ),
                ),
            ),
            new OA\Response(response: '401', description: 'Not authenticated', content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class))),
        ],
    )]
    #[Route('/time', name: 'time', methods: ['GET'])]
    public function time(): JsonResponse
    {
        return $this->successResponse(['serverTime' => PartySessionResource::instant($this->clock->now())]);
    }

    /** @param Closure(Uuid, Uuid): SteerPartyCommand $command builds the command for the party's and the caller's IDs */
    private function steer(string $publicId, AuthenticatedUserIdentityInterface $user, Closure $command): JsonResponse
    {
        $session = $this->sessionPort->findByPublicIdentifier($publicId);
        if ($session === null || !$this->belongsTo($session->getId(), $user)) {
            return $this->notFound();
        }

        $steer = $command($session->getId(), Uuid::fromString($user->getId()));
        $result = $this->dispatch($steer);

        return $this->successResponse([
            'requestId' => $steer->requestId->toString(),
            'revision' => $result->commandRevision,
            'party' => $this->party($result, $user),
        ]);
    }

    /** @return PartyTurnResult<mixed> */
    private function dispatch(object $command): PartyTurnResult
    {
        $result = $this->commandBus->dispatch($command)->last(HandledStamp::class)?->getResult();

        return $result instanceof PartyTurnResult ? $result : throw new \UnexpectedValueException('The party handler answered no turn.');
    }

    /**
     * The party the turn left, as the caller sees it.
     *
     * @param PartyTurnResult<mixed> $result
     *
     * @return array<string, mixed>
     */
    private function party(PartyTurnResult $result, AuthenticatedUserIdentityInterface $user): array
    {
        return PartySessionResource::from($this->identities->session($result->session, $result->observedAt, $result->members, Uuid::fromString($user->getId())));
    }
}
