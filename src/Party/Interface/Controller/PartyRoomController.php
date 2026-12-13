<?php

declare(strict_types=1);

namespace App\Party\Interface\Controller;

use App\Auth\Application\Port\AuthenticatedUserIdentityInterface;
use App\Party\Application\Command\CreatePartyRoomCommand;
use App\Party\Application\Command\DeletePartyRoomCommand;
use App\Party\Application\Command\ForgetPartyRoomMemberCommand;
use App\Party\Application\Command\RenamePartyRoomCommand;
use App\Party\Application\DTO\PartyRoomView;
use App\Party\Application\Service\PartyRoomViews;
use App\Party\Interface\Request\PartyRoomNameRequest;
use App\Party\Interface\Resource\PartyRoomMemberResource;
use App\Party\Interface\Resource\PartyRoomPastPartyResource;
use App\Party\Interface\Resource\PartyRoomPreviewResource;
use App\Party\Interface\Resource\PartyRoomResource;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Interface\Controller\ApiResponsesTrait;
use App\Shared\Interface\DTO\ApiError;
use App\Shared\Interface\DTO\ValidationError;
use OpenApi\Spec as OA;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * Party rooms: named rooms with a permanent link, in which their owners start parties one after
 * another with `POST /api/party/sessions/` and `roomId`. Any signed-in user opens a room's link;
 * only the owner lists, renames and deletes their rooms and manages the people a room remembers.
 * Everyone who took part in a room's party reads its recap while the room exists.
 */
#[OA\Tag(name: 'Party', description: 'Watch party session endpoints')]
#[Route('/api/party/rooms', name: 'party_room_')]
final class PartyRoomController
{
    use ApiResponsesTrait;

    public function __construct(
        private readonly MessageBusInterface $commandBus,
        private readonly PartyRoomViews $views,
    ) {
    }

    #[OA\Operation\Get(
        path: '/api/party/rooms',
        summary: 'List the caller\'s party rooms',
        description: 'The rooms the caller owns, the oldest first, each with the party running in it.',
        responses: [
            new OA\Response(
                response: '200',
                description: 'Success',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(type: 'object', properties: ['data' => new OA\Schema(type: 'array', items: new OA\Schema(ref: PartyRoomResource::class))]),
                ),
            ),
            new OA\Response(response: '401', description: 'Not authenticated', content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class))),
        ],
    )]
    #[Route('', name: 'index', methods: ['GET'])]
    public function index(#[CurrentUser] AuthenticatedUserIdentityInterface $user): JsonResponse
    {
        return Uuid::fromString($user->getId())
            |> $this->views->roomsOf(...)
            |> PartyRoomResource::collection(...)
            |> $this->successResponse(...);
    }

    #[OA\Operation\Post(
        path: '/api/party/rooms',
        summary: 'Open a party room',
        description: 'Opens a named room with a permanent link that the caller owns and starts parties in. Only a user who may host parties opens one.',
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\MediaType(mediaType: 'application/json', schema: new OA\Schema(ref: PartyRoomNameRequest::class)),
        ),
        responses: [
            new OA\Response(
                response: '201',
                description: 'Created',
                content: new OA\MediaType\Json(schema: new OA\Schema(type: 'object', properties: ['data' => new OA\Schema(ref: PartyRoomResource::class)])),
            ),
            new OA\Response(response: '401', description: 'Not authenticated', content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class))),
            new OA\Response(
                response: '409',
                description: 'The caller may not host parties (`error.details.reason` `party_may_not_host`)',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
            new OA\Response(response: '422', description: 'Validation error', content: new OA\MediaType\Json(schema: new OA\Schema(ref: ValidationError::class))),
        ],
    )]
    #[Route('', name: 'create', methods: ['POST'])]
    public function create(#[MapRequestPayload] PartyRoomNameRequest $payload, #[CurrentUser] AuthenticatedUserIdentityInterface $user): JsonResponse
    {
        $room = $this->dispatch(new CreatePartyRoomCommand(Uuid::fromString($user->getId()), $payload->name));

        return $this->created(['data' => $room |> $this->view(...) |> PartyRoomResource::from(...)]);
    }

    #[OA\Operation\Patch(
        path: '/api/party/rooms/{publicId}',
        summary: 'Rename a party room',
        description: 'Gives the caller\'s room a new name. Its link stays the same.',
        parameters: [
            new OA\Parameter(
                name: 'publicId',
                in: 'path',
                required: true,
                schema: new OA\Schema(type: 'string', minLength: PublicId::LENGTH, maxLength: PublicId::LENGTH, pattern: PublicId::SCHEMA_PATTERN),
            ),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\MediaType(mediaType: 'application/json', schema: new OA\Schema(ref: PartyRoomNameRequest::class)),
        ),
        responses: [
            new OA\Response(
                response: '200',
                description: 'Success',
                content: new OA\MediaType\Json(schema: new OA\Schema(type: 'object', properties: ['data' => new OA\Schema(ref: PartyRoomResource::class)])),
            ),
            new OA\Response(response: '401', description: 'Not authenticated', content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class))),
            new OA\Response(response: '403', description: 'The room is not the caller\'s', content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class))),
            new OA\Response(response: '404', description: 'No party room has the public ID', content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class))),
            new OA\Response(response: '422', description: 'Validation error', content: new OA\MediaType\Json(schema: new OA\Schema(ref: ValidationError::class))),
        ],
    )]
    #[Route('/{publicId}', name: 'rename', requirements: ['publicId' => PublicId::PATTERN], methods: ['PATCH'])]
    public function rename(string $publicId, #[MapRequestPayload] PartyRoomNameRequest $payload, #[CurrentUser] AuthenticatedUserIdentityInterface $user): JsonResponse
    {
        return $this->dispatch(new RenamePartyRoomCommand(PublicId::fromString($publicId), Uuid::fromString($user->getId()), $payload->name))
            |> $this->view(...)
            |> PartyRoomResource::from(...)
            |> $this->successResponse(...);
    }

    #[OA\Operation\Delete(
        path: '/api/party/rooms/{publicId}',
        summary: 'Delete a party room',
        description: 'Deletes the caller\'s room with the people it remembers and its ended parties, whose recaps go with them. A party running in the room plays on without it. The room\'s link then answers 404.',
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
            new OA\Response(response: '401', description: 'Not authenticated', content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class))),
            new OA\Response(response: '403', description: 'The room is not the caller\'s', content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class))),
            new OA\Response(response: '404', description: 'No party room has the public ID', content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class))),
        ],
    )]
    #[Route('/{publicId}', name: 'delete', requirements: ['publicId' => PublicId::PATTERN], methods: ['DELETE'])]
    public function delete(string $publicId, #[CurrentUser] AuthenticatedUserIdentityInterface $user): JsonResponse
    {
        $this->commandBus->dispatch(new DeletePartyRoomCommand(PublicId::fromString($publicId), Uuid::fromString($user->getId())));

        return $this->noContent();
    }

    #[OA\Operation\Get(
        path: '/api/party/rooms/{publicId}/preview',
        summary: 'Preview a party room from its link',
        description: 'Answers any signed-in user with the room\'s name, its owner\'s display name and the party running in it, as that party\'s own preview shows it to the caller: a person the room remembers is `invited` and joins with `POST /api/party/sessions/{publicId}/join`, and anyone else asks to join. While no party runs, the room waits, `party` is null and there is nothing to ask to join.',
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
                description: 'Success',
                content: new OA\MediaType\Json(schema: new OA\Schema(type: 'object', properties: ['data' => new OA\Schema(ref: PartyRoomPreviewResource::class)])),
            ),
            new OA\Response(response: '401', description: 'Not authenticated', content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class))),
            new OA\Response(response: '404', description: 'No party room has the public ID', content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class))),
        ],
    )]
    #[Route('/{publicId}/preview', name: 'preview', requirements: ['publicId' => PublicId::PATTERN], methods: ['GET'])]
    public function preview(string $publicId, #[CurrentUser] AuthenticatedUserIdentityInterface $user): JsonResponse
    {
        return $this->views->preview(PublicId::fromString($publicId), Uuid::fromString($user->getId()))
            |> PartyRoomPreviewResource::from(...)
            |> $this->successResponse(...);
    }

    #[OA\Operation\Get(
        path: '/api/party/rooms/{publicId}/members',
        summary: 'List the people a party room remembers',
        description: 'Everyone who held an invitation to one of the room\'s parties and was not removed since, the first remembered first. They join the room\'s later parties without an invitation. Only the room\'s owner reads the list.',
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
                description: 'Success',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(type: 'object', properties: ['data' => new OA\Schema(type: 'array', items: new OA\Schema(ref: PartyRoomMemberResource::class))]),
                ),
            ),
            new OA\Response(response: '401', description: 'Not authenticated', content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class))),
            new OA\Response(response: '403', description: 'The room is not the caller\'s', content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class))),
            new OA\Response(response: '404', description: 'No party room has the public ID', content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class))),
        ],
    )]
    #[Route('/{publicId}/members', name: 'member_index', requirements: ['publicId' => PublicId::PATTERN], methods: ['GET'])]
    public function members(string $publicId, #[CurrentUser] AuthenticatedUserIdentityInterface $user): JsonResponse
    {
        return $this->views->remembered(PublicId::fromString($publicId), Uuid::fromString($user->getId()))
            |> PartyRoomMemberResource::collection(...)
            |> $this->successResponse(...);
    }

    #[OA\Operation\Delete(
        path: '/api/party/rooms/{publicId}/members/{userPublicId}',
        summary: 'Forget a person a party room remembers',
        description: 'Takes the person off the room\'s list, so they ask to join its later parties unless a host invites them again. An invitation they hold to a party already running stays. Naming a person the room does not remember changes nothing.',
        parameters: [
            new OA\Parameter(
                name: 'publicId',
                in: 'path',
                required: true,
                schema: new OA\Schema(type: 'string', minLength: PublicId::LENGTH, maxLength: PublicId::LENGTH, pattern: PublicId::SCHEMA_PATTERN),
            ),
            new OA\Parameter(
                name: 'userPublicId',
                in: 'path',
                required: true,
                schema: new OA\Schema(type: 'string', minLength: PublicId::LENGTH, maxLength: PublicId::LENGTH, pattern: PublicId::SCHEMA_PATTERN),
            ),
        ],
        responses: [
            new OA\Response(response: '204', description: 'The room does not remember the person'),
            new OA\Response(response: '401', description: 'Not authenticated', content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class))),
            new OA\Response(response: '403', description: 'The room is not the caller\'s', content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class))),
            new OA\Response(response: '404', description: 'No party room has the public ID, or no user has the user public ID', content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class))),
        ],
    )]
    #[Route(
        '/{publicId}/members/{userPublicId}',
        name: 'member_remove',
        requirements: ['publicId' => PublicId::PATTERN, 'userPublicId' => PublicId::PATTERN],
        methods: ['DELETE'],
    )]
    public function forget(string $publicId, string $userPublicId, #[CurrentUser] AuthenticatedUserIdentityInterface $user): JsonResponse
    {
        $this->commandBus->dispatch(new ForgetPartyRoomMemberCommand(
            PublicId::fromString($publicId),
            Uuid::fromString($user->getId()),
            PublicId::fromString($userPublicId),
        ));

        return $this->noContent();
    }

    #[OA\Operation\Get(
        path: '/api/party/rooms/{publicId}/recaps',
        summary: 'List a party room\'s past parties',
        description: 'The room\'s ended parties whose recap the caller reads, the latest first: those they took part in and were not removed from. A room keeps its parties\' recaps while it exists; read one with `GET /api/party/sessions/{publicId}/recap`.',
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
                description: 'Success',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(type: 'object', properties: ['data' => new OA\Schema(type: 'array', items: new OA\Schema(ref: PartyRoomPastPartyResource::class))]),
                ),
            ),
            new OA\Response(response: '401', description: 'Not authenticated', content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class))),
            new OA\Response(response: '404', description: 'No party room has the public ID', content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class))),
        ],
    )]
    #[Route('/{publicId}/recaps', name: 'recaps', requirements: ['publicId' => PublicId::PATTERN], methods: ['GET'])]
    public function recaps(string $publicId, #[CurrentUser] AuthenticatedUserIdentityInterface $user): JsonResponse
    {
        return $this->views->pastParties(PublicId::fromString($publicId), Uuid::fromString($user->getId()))
            |> PartyRoomPastPartyResource::collection(...)
            |> $this->successResponse(...);
    }

    /** The room whose ID the handler returned, as the room list shows it. */
    private function view(mixed $roomId): PartyRoomView
    {
        assert($roomId instanceof Uuid);

        return $this->views->room($roomId);
    }

    private function dispatch(object $command): mixed
    {
        return $this->commandBus->dispatch($command)->last(HandledStamp::class)?->getResult();
    }
}
