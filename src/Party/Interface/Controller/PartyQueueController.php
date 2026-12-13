<?php

declare(strict_types=1);

namespace App\Party\Interface\Controller;

use App\Auth\Application\Port\AuthenticatedUserIdentityInterface;
use App\Party\Application\Command\AddPartyItemCommand;
use App\Party\Application\Command\MovePartyItemCommand;
use App\Party\Application\Command\PartyInput;
use App\Party\Application\Command\RemovePartyItemCommand;
use App\Party\Application\DTO\PartyTurnResult;
use App\Party\Application\Port\PartyMemberPortInterface;
use App\Party\Application\Port\PartyPublicIdentityPortInterface;
use App\Party\Application\Port\PartySessionPortInterface;
use App\Party\Interface\Request\AddPartyItemRequest;
use App\Party\Interface\Request\MovePartyItemRequest;
use App\Party\Interface\Request\PartyMediaReferenceInput;
use App\Party\Interface\Request\PartyStepRequest;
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
 * The party's up-next queue: every member adds what they can see in their own libraries, and
 * the host moves and removes waiting items; skipping the current item is a playback command.
 * Each change is a command with a request ID and takes a turn on the party, so every member
 * sees the new queue in the party's state.
 */
#[OA\Tag(name: 'Party', description: 'Watch party session endpoints')]
#[Route('/api/party/sessions/{publicId}/queue', name: 'party_queue_')]
final class PartyQueueController
{
    use ApiResponsesTrait;
    use PartyMembershipTrait;

    public function __construct(
        private readonly MessageBusInterface $commandBus,
        private readonly PartySessionPortInterface $sessionPort,
        private readonly PartyPublicIdentityPortInterface $identities,
        private readonly PartyMemberPortInterface $memberPort,
    ) {
    }

    #[OA\Operation\Post(
        path: '/api/party/sessions/{publicId}/queue',
        summary: 'Add to the party queue',
        description: 'Adds a video or episode to a watch party, or a song or an album\'s songs to a jam, at the end of the queue, recording the caller as its adder. The caller must see the media in their own libraries.',
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\MediaType(mediaType: 'application/json', schema: new OA\Schema(ref: AddPartyItemRequest::class)),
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
            new OA\Response(response: '401', description: 'Not authenticated', content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class))),
            new OA\Response(response: '404', description: 'The session does not exist, the caller takes no part in it, or the media does not exist or the caller cannot see it', content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class))),
            new OA\Response(response: '409', description: 'Parties are switched off (`error.details.reason` `parties_switched_off`), the party has ended (`party_ended`), or its queue holds as many items as a queue may (`party_queue_full`)', content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class))),
            new OA\Response(response: '422', description: 'Validation error, or media of a kind the party does not play', content: new OA\MediaType\Json(schema: new OA\Schema(ref: ValidationError::class))),
        ],
    )]
    #[Route('', name: 'add', methods: ['POST'])]
    public function add(string $publicId, #[MapRequestPayload] AddPartyItemRequest $payload, #[CurrentUser] AuthenticatedUserIdentityInterface $user): JsonResponse
    {
        return $this->command(
            $publicId,
            $user,
            static fn (Uuid $sessionId, Uuid $userId, Uuid $requestId): AddPartyItemCommand => new AddPartyItemCommand(
                $sessionId,
                $userId,
                $requestId,
                PartyMediaReferenceInput::reference($payload->item ?? []),
            ),
            PartyInput::requestId($payload->requestId),
        );
    }

    #[OA\Operation\Post(
        path: '/api/party/sessions/{publicId}/queue/{itemId}/move',
        summary: 'Move a waiting item in the party queue (host only)',
        description: 'The waiting items keep the places they hold in the queue between them, and the item takes the place at `index` among them.',
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\MediaType(mediaType: 'application/json', schema: new OA\Schema(ref: MovePartyItemRequest::class)),
        ),
        parameters: [
            new OA\Parameter(
                name: 'publicId',
                in: 'path',
                required: true,
                schema: new OA\Schema(type: 'string', minLength: PublicId::LENGTH, maxLength: PublicId::LENGTH, pattern: PublicId::SCHEMA_PATTERN),
            ),
            new OA\Parameter(
                name: 'itemId',
                in: 'path',
                description: 'The queue item\'s public ID',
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
            new OA\Response(response: '401', description: 'Not authenticated', content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class))),
            new OA\Response(response: '403', description: 'The caller is a member of the session but not its host', content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class))),
            new OA\Response(response: '404', description: 'The session does not exist, the caller takes no part in it, or its queue holds no such item', content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class))),
            new OA\Response(response: '409', description: 'The party has ended (`error.details.reason` `party_ended`), or the item is no longer waiting: it is current, or it has played or was skipped', content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class))),
            new OA\Response(response: '422', description: 'Validation error', content: new OA\MediaType\Json(schema: new OA\Schema(ref: ValidationError::class))),
        ],
    )]
    #[Route('/{itemId}/move', name: 'move', requirements: ['itemId' => PublicId::PATTERN], methods: ['POST'])]
    public function move(string $publicId, string $itemId, #[MapRequestPayload] MovePartyItemRequest $payload, #[CurrentUser] AuthenticatedUserIdentityInterface $user): JsonResponse
    {
        return $this->command(
            $publicId,
            $user,
            static fn (Uuid $sessionId, Uuid $userId, Uuid $requestId): MovePartyItemCommand => new MovePartyItemCommand(
                $sessionId,
                $userId,
                $requestId,
                PublicId::fromString($itemId),
                $payload->index,
            ),
            PartyInput::requestId($payload->requestId),
        );
    }

    #[OA\Operation\Post(
        path: '/api/party/sessions/{publicId}/queue/{itemId}/remove',
        summary: 'Remove a waiting item from the party queue (host only)',
        description: 'A removed item is gone from the queue and from the party\'s recap. The current item is skipped with the `skip` playback command instead.',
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
            new OA\Parameter(
                name: 'itemId',
                in: 'path',
                description: 'The queue item\'s public ID',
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
            new OA\Response(response: '401', description: 'Not authenticated', content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class))),
            new OA\Response(response: '403', description: 'The caller is a member of the session but not its host', content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class))),
            new OA\Response(response: '404', description: 'The session does not exist, the caller takes no part in it, or its queue holds no such item', content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class))),
            new OA\Response(response: '409', description: 'The party has ended (`error.details.reason` `party_ended`), or the item is no longer waiting: it is current, or it has played or was skipped', content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class))),
            new OA\Response(response: '422', description: 'Validation error', content: new OA\MediaType\Json(schema: new OA\Schema(ref: ValidationError::class))),
        ],
    )]
    #[Route('/{itemId}/remove', name: 'remove', requirements: ['itemId' => PublicId::PATTERN], methods: ['POST'])]
    public function remove(string $publicId, string $itemId, #[MapRequestPayload] PartyStepRequest $payload, #[CurrentUser] AuthenticatedUserIdentityInterface $user): JsonResponse
    {
        return $this->command(
            $publicId,
            $user,
            static fn (Uuid $sessionId, Uuid $userId, Uuid $requestId): RemovePartyItemCommand => new RemovePartyItemCommand(
                $sessionId,
                $userId,
                $requestId,
                PublicId::fromString($itemId),
            ),
            PartyInput::requestId($payload->requestId),
        );
    }

    /** @param Closure(Uuid, Uuid, Uuid): object $command builds the command for the party's, the caller's and the request's IDs */
    private function command(string $publicId, AuthenticatedUserIdentityInterface $user, Closure $command, Uuid $requestId): JsonResponse
    {
        $session = $this->sessionPort->findByPublicIdentifier($publicId);
        if ($session === null || !$this->belongsTo($session->getId(), $user)) {
            return $this->notFound();
        }

        $userId = Uuid::fromString($user->getId());
        $result = $this->commandBus->dispatch($command($session->getId(), $userId, $requestId))->last(HandledStamp::class)?->getResult();
        if (!$result instanceof PartyTurnResult) {
            throw new \UnexpectedValueException('The party handler answered no turn.');
        }

        return $this->successResponse([
            'requestId' => $requestId->toString(),
            'revision' => $result->commandRevision,
            'party' => PartySessionResource::from($this->identities->session($result->session, $result->observedAt, $result->members, $userId)),
        ]);
    }
}
